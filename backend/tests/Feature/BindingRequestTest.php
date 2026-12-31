<?php

namespace Tests\Feature;

use App\Models\BindingRequest;
use App\Models\Campus;
use App\Models\Guardian;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\StudentLineBinding;
use App\Models\User;
use App\Services\ParentBinding\BindingRequestService;
use App\Services\ParentBinding\LineBindingWriter;
use App\Services\ParentBinding\ParentGuardianAccessService;
use Database\Factories\CampusFactory;
use Database\Factories\StudentFactory;
use Database\Factories\UserCampusFactory;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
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
        $this->beforeApplicationDestroyed(function (): void {
            BindingRequest::flushEventListeners();
            StudentGuardian::flushEventListeners();
        });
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
        $this->assertSame(['phone_new', true, 'mother', (int) $child->id], [$row['check'], $row['ready'], $row['relationship'], $row['candidates'][0]['id']]);
        $this->review([['id' => $row['id'], 'student_id' => $child->id]])->assertOk()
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

        $this->review([['id' => $row['id'], 'student_id' => $child->id]])->assertJsonPath('results.0.result', 'approved');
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
        $this->review([['id' => $this->pending()[0]['id'], 'student_id' => $child->id]])->assertJsonPath('results.0.result', 'approved');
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

    /** The reviewer learns that a person must check, never that another campus is the reason. */
    public function test_what_the_old_campus_did_with_a_transferred_child_stops_a_batch_without_saying_why(): void
    {
        $other = $this->campusWithLine();
        [$removed, $hasDad, $clear] = array_map(fn ($n) => $this->student($n, null, $other), ['轉學甲', '轉學乙', '轉學丙']);
        $writer = app(LineBindingWriter::class);
        $writer->bind($removed, 'U-mom', 'pairing_code');
        $writer->bind($hasDad, 'U-dad', 'pairing_code');
        $mom = fn () => StudentGuardian::query()->where('student_id', $removed->id);
        $mom()->update(['status' => StudentGuardian::STATUS_REVOKED]);
        StudentLineBinding::query()->where('line_user_id', 'U-mom')->delete();
        Student::query()->whereIn('id', [$removed->id, $hasDad->id, $clear->id])->update(['CampusID' => $this->campus->id]);
        foreach (['轉學甲' => '0911000111', '轉學乙' => '0911000222', '轉學丙' => '0911000333'] as $name => $phone) {
            $this->ask('U-mom', $name, $phone);
        }
        $checks = fn () => array_column($this->pending(), 'check');

        $this->assertSame(['confirm_person', 'confirm_person', 'phone_new'], $checks());
        $this->assertSame([false, false, true], array_column($this->pending(), 'ready'));
        Student::query()->whereKey($removed->id)->update(['parent_phone' => '0911000111']);
        Student::query()->whereKey($hasDad->id)->update(['parent_phone' => '0911000222']);
        $this->assertSame(['confirm_person', 'confirm_person'], array_slice($checks(), 0, 2), 'a matching phone does not hide it');
        $mom()->update(['campus_id' => null]);
        $this->assertSame('confirm_person', $checks()[0], 'nor does a link without a campus');

        $items = array_map(fn ($r) => ['id' => $r['id'], 'student_id' => $r['candidates'][0]['id']], $this->pending());
        $this->assertSame(['needs_check', 'needs_check', 'approved'], array_column($this->review($items)->json('results'), 'result'));
        // Found by searching after a wrong name: told once, then confirmed by hand.
        $this->ask('U-mom', '打錯名字');
        $pick = ['id' => array_column($this->pending(), 'id', 'claimed_name')['打錯名字'], 'student_id' => $removed->id];
        $this->review([$pick], ['confirmed' => true])->assertJsonPath('results.0.result', 'confirm_person');
        $this->review([$pick + ['check' => 'confirm_person']], ['confirmed' => true])->assertJsonPath('results.0.result', 'approved');

        // The same facts recorded by this campus are named.
        StudentLineBinding::query()->where('line_user_id', 'U-dad')->update(['campus_id' => $this->campus->id]);
        $this->assertSame('phone_match', $checks()[1], 'at this campus a second parent with the registered phone is clear');
        Student::query()->whereKey($hasDad->id)->update(['parent_phone' => null]);
        $this->assertSame('has_parent', $checks()[1]);
        $mom()->update(['status' => StudentGuardian::STATUS_REVOKED, 'campus_id' => $this->campus->id]);
        $this->assertSame('removed_before', $checks()[0]);
    }

    public function test_another_parent_bound_anywhere_else_always_needs_a_person(): void
    {
        $here = (int) $this->campus->id;
        $there = (int) $this->campusWithLine()->id;
        $child = $this->student('王小明');
        $this->ask('U-new', '王小明', '0911000111');
        // campuses that recorded another parent => [no phone registered, the registered phone matches]
        $cases = [
            [[], 'phone_new', 'phone_match'],
            [[$here], 'has_parent', 'phone_match'],
            [[$there], 'confirm_person', 'confirm_person'],
            [[null], 'confirm_person', 'confirm_person'],
            [[$here, $there], 'confirm_person', 'confirm_person'],
            [[$there, $here], 'confirm_person', 'confirm_person'],
            [[$here, null], 'confirm_person', 'confirm_person'],
        ];
        foreach ($cases as [$campuses, $unregistered, $matching]) {
            StudentLineBinding::query()->delete();
            foreach ($campuses as $i => $campusId) {
                StudentLineBinding::query()->create(['student_id' => $child->id, 'line_user_id' => "U-parent{$i}", 'campus_id' => $campusId,
                    'bound_at' => now(), 'verified_at' => now(), 'verification_method' => 'contact_phone']);
            }
            foreach ([null => $unregistered, '0911000111' => $matching] as $phone => $expected) {
                $child->update(['parent_phone' => $phone ?: null]);
                $row = $this->pending()[0];
                $this->assertSame([$expected, in_array($expected, ['phone_new', 'phone_match'], true)], [$row['check'], $row['ready']],
                    json_encode([$campuses, $phone]));
            }
        }

        // The last case, both campuses and a matching phone: not in a batch, but by hand.
        $item = [['id' => $this->pending()[0]['id'], 'student_id' => $child->id]];
        $this->review($item)->assertJsonPath('results.0.result', 'needs_check');
        $this->review($item, ['confirmed' => true])->assertJsonPath('results.0.result', 'approved');
    }

    public function test_a_phone_only_another_campus_vouches_for_always_needs_a_person(): void
    {
        config(['perfflags.multi_guardian_enabled' => true]);
        $here = (int) $this->campus->id;
        $there = (int) $this->campusWithLine()->id;
        [$a, $b] = ['0911000001', '0911000002'];
        $child = $this->student('王小明');
        $this->ask('U-new', '王小明', $b);
        $links = function (array $rows, string $status) use ($child): void {
            StudentGuardian::query()->delete();
            foreach ($rows as $i => [$campusId, $phone]) {
                $guardian = Guardian::query()->firstOrCreate(['phone_normalized' => $phone, 'display_name' => "家長{$i}"], ['phone' => $phone]);
                StudentGuardian::query()->create(['student_id' => $child->id, 'guardian_id' => $guardian->id, 'campus_id' => $campusId,
                    'is_primary' => $i === 0, 'status' => $status, 'source' => StudentGuardian::SOURCE_LEGACY_PHONE]);
            }
        };
        // Written past the model, which would mirror the number into a guardian link of this campus.
        $registered = fn (?string $phone) => DB::table('Student')->where('id', $child->id)->update(['parent_phone' => $phone]);
        // number on the student, guardians recorded as [campus, phone] => verdict for a parent who typed $b
        $cases = [
            [$b, [], 'phone_match'],
            [$b, [[$there, $b]], 'phone_match'],
            [$a, [[$here, $a], [$here, $b]], 'phone_match'],
            [null, [], 'phone_new'],
            [$a, [[$here, $a]], 'phone_differs'],
            [$b, [[$here, $a]], 'phone_differs'],
            [$a, [[$here, $a], [$there, $b]], 'confirm_person'],
            [$a, [[$here, $a], [null, $b]], 'confirm_person'],
            [$a, [[$there, $b], [$here, $a]], 'confirm_person'],
            [$a, [[$there, $b]], 'confirm_person'],
            [null, [[$there, $b]], 'confirm_person'],
            [null, [[$there, $a]], 'confirm_person'],
            [$b, [[$there, $a]], 'confirm_person'],
            [$b, [[$here, $a], [$there, $b]], 'confirm_person'],
        ];
        foreach ([StudentGuardian::STATUS_ACTIVE, StudentGuardian::STATUS_READ_ONLY] as $status) {
            foreach ($cases as $case) {
                [$phone, $rows, $expected] = $case;
                $registered($phone);
                $links($rows, $status);
                $row = $this->pending()[0];
                $this->assertSame([$expected, in_array($expected, ['phone_match', 'phone_new'], true)], [$row['check'], $row['ready']], json_encode([$status, $case]));
            }
        }

        // The link moves to the old campus between the list and the press.
        $registered($a);
        $links([[$here, $a], [$here, $b]], StudentGuardian::STATUS_ACTIVE);
        $item = ['id' => $this->pending()[0]['id'], 'student_id' => $child->id];
        $links([[$here, $a], [$there, $b]], StudentGuardian::STATUS_ACTIVE);
        $told = Http::recorded()->count();
        foreach ([false, true] as $confirmed) {
            $this->review([$item + ['check' => 'phone_match']], ['confirmed' => $confirmed])->assertJsonPath('results.0.result', 'confirm_person');
        }
        $this->review([$item])->assertJsonPath('results.0.result', 'needs_check');
        $this->assertSame([0, 1, $told], [StudentLineBinding::query()->count(), count($this->pending()), Http::recorded()->count()]);

        config(['perfflags.multi_guardian_enabled' => false]);
        $this->assertSame('phone_differs', $this->pending()[0]['check'], 'without the guardian rule only the number on the student counts');
    }

    public function test_an_approval_that_cannot_open_the_portal_is_undone_and_stays_waiting(): void
    {
        $child = $this->student('王小明');
        $this->ask('U-a', '王小明', '0911000111');
        $told = Http::recorded()->count();
        $broken = true;
        StudentGuardian::saving(function () use (&$broken): void {
            throw_if($broken, new RuntimeException('synthetic'));
        });
        $item = [['id' => $this->pending()[0]['id'], 'student_id' => $child->id]];
        $this->review($item)->assertJsonPath('results.0', ['id' => $item[0]['id'], 'result' => 'failed', 'notified' => false]);

        $this->assertSame(['pending', '0911000111'], [BindingRequest::query()->sole()->status, BindingRequest::query()->sole()->phone]);
        $this->assertSame(0, StudentLineBinding::query()->count());
        $this->assertSame($told, Http::recorded()->count(), 'the parent is not told it worked');

        $broken = false;
        $this->review($item)->assertJsonPath('results.0.result', 'approved');
        $this->assertSame([(int) $child->id], $this->childrenOf('U-a'));
    }

    public function test_a_failed_query_leaves_no_name_or_phone_in_the_error(): void
    {
        $this->student('王小明');
        $this->ask('U-a', '王小明', '0911000111');
        $service = app(BindingRequestService::class);
        $logged = '';
        Log::listen(function ($m) use (&$logged): void {
            $logged .= $m->message . json_encode($m->context, JSON_UNESCAPED_UNICODE);
        });
        $error = function (callable $call): string {
            try {
                $call();
            } catch (\Throwable $e) {
                return $e . $e->getPrevious();
            }
            $this->fail('expected an error');
        };
        BindingRequest::creating(fn () => DB::table('no_such_table')->insert(['phone' => '0911000222', 'name' => '孩子乙']));
        $seen = $error(fn () => $service->submit((int) $this->campus->id, 'U-b', '孩子乙', 'mother', '0911000222', 1));
        $seen .= $error(function () use ($service): void {
            BindingRequest::retrieved(fn (BindingRequest $r) => DB::table('no_such_table')->where('phone', $r->phone)->where('name', $r->claimed_name)->get());
            $service->pending((int) $this->campus->id);
        });

        $this->assertStringContainsString('query failed', $seen);
        $this->assertStringContainsString('query_failed', $logged);
        $this->assertDoesNotMatchRegularExpression('/0911000|王小明|孩子乙/u', $seen . $logged);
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
        $results = $this->review(array_map(fn ($r) => ['id' => $r['id'], 'student_id' => $child->id], $rows))->json('results');
        $this->assertSame(['approved', 'changed'], array_column($results, 'result'));
        $this->assertSame(['has_parent', false], [$this->pending()[0]['check'], $this->pending()[0]['ready']]);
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
        $this->assertSame(array_fill(0, 3, ['phone_new', true]), array_map(fn ($r) => [$r['check'], $r['ready']], $rows));

        // The same guardian at this campus is this campus's own information.
        $this->guards($guardian, $this->student('本校手足'));
        $this->assertSame(['phone_new', 'phone_shared', 'phone_new'], array_column($this->pending(), 'check'));

        // Children without a registered phone are approved together, whatever another campus has; the shared one waits.
        $items = array_map(fn ($i, $r) => $i + ['id' => $r['id']], $items, $rows);
        $this->assertSame(['approved', 'needs_check', 'approved'], array_column($this->review($items)->json('results'), 'result'));
        $this->assertSame([null, '0911000002', null], BindingRequest::query()->orderBy('id')->pluck('phone')->all());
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

    public function test_the_reviewer_finds_only_this_campus_students_without_a_name_in_the_address(): void
    {
        $other = $this->campusWithLine();
        $child = $this->student('王小明');
        $this->student('王小華')->update(['enable' => 0]);
        $this->student('王小美', null, $other);
        $find = fn (string $name, ?User $as = null, ?int $campusId = null) => $this->postJson('/api/v1/binding-requests/students',
            ['campus_id' => $campusId ?? $this->campus->id, 'name' => $name], $this->hdr($as));

        $this->assertSame([['id', 'name', 'school', 'grade_id'], $child->id], [array_keys($find('王小')->assertOk()->json('data.0')), $find('王小')->json('data.0.id')]);
        $find('王小')->assertJsonCount(1, 'data');
        $find(' ')->assertStatus(422);
        $find('王小', $this->directorOf($other))->assertStatus(403);
        $teacher = UserFactory::new()->teacher()->create();
        UserCampusFactory::new()->create(['UserID' => $teacher->id, 'CampusID' => $this->campus->id, 'Approved' => true]);
        $find('王小', $teacher)->assertStatus(403);
        $this->getJson('/api/v1/binding-requests/students?campus_id=' . $this->campus->id . '&name=x', $this->hdr())->assertStatus(405);

        config(['feature_flags.values' => []]);
        $find('王小')->assertExactJson(['data' => []]);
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
