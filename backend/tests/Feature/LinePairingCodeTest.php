<?php

namespace Tests\Feature;

use App\Models\Campus;
use App\Models\Guardian;
use App\Models\PairingCredential;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\StudentLineBinding;
use App\Models\User;
use App\Services\ParentBinding\GuardianSyncService;
use App\Services\ParentBinding\LinePairingService;
use App\Services\ParentBinding\ParentGuardianAccessService;
use Database\Factories\CampusFactory;
use Database\Factories\StudentFactory;
use Database\Factories\UserCampusFactory;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** PB-05 (#1441): staff issue a one-time code; the parent sends it to the campus LINE OA to bind. */
class LinePairingCodeTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campus;

    private User $director;

    protected function setUp(): void
    {
        parent::setUp();
        config(['feature_flags.values' => ['FEATURE_PARENT_BINDING_PAIRING' => true]]);
        $this->campus = CampusFactory::new()->create();
        DB::table('Campus')->where('id', $this->campus->id)->update(['messaging_channel_token' => 'pair-test-token', 'messaging_channel_secret' => 'pair-test-secret']);
        $this->campus->refresh();
        $this->director = $this->userFor($this->campus, UserFactory::new()->director());
    }

    private function userFor(Campus $campus, UserFactory $factory): User
    {
        $user = $factory->create();
        UserCampusFactory::new()->create(['UserID' => $user->id, 'CampusID' => $campus->id, 'Approved' => true]);

        return $user;
    }

    private function student(?Campus $campus = null): Student
    {
        return StudentFactory::new()->create(['CampusID' => ($campus ?? $this->campus)->id, 'enable' => 1]);
    }

    private function fakeLine(bool $botInfo = true): void
    {
        Http::fake([
            'https://api.line.me/v2/bot/info' => $botInfo ? Http::response(['basicId' => '@abc123'], 200) : Http::response([], 500),
            'https://api.line.me/v2/bot/message/reply' => Http::response(['ok' => true], 200),
        ]);
    }

    private function hdr(User $user): array
    {
        return ['X-User-Id' => (string) $user->id];
    }

    private function issue(Student $student, array $body = [], ?User $as = null)
    {
        return $this->postJson("/api/v1/students/{$student->id}/line-pairing-codes", $body, $this->hdr($as ?? $this->director));
    }

    /** Issues through the service and returns the raw code (the API only exposes it inside the chat link). */
    private function code(Student $student, ?Campus $campus = null, int $ttl = 168): string
    {
        return app(LinePairingService::class)->issue($student, (int) ($campus ?? $this->campus)->id, null, $ttl)['code'];
    }

    private function row(string $code): PairingCredential
    {
        return PairingCredential::where('token_hash', hash('sha256', strtoupper($code)))->firstOrFail();
    }

    private function send(Campus $campus, string $lineUserId, string $text): void
    {
        $secret = 'pair-test-secret';
        DB::table('Campus')->where('id', $campus->id)->update(['messaging_channel_secret' => $secret, 'messaging_channel_token' => 'pair-test-token']);
        $body = json_encode(['events' => [[
            'type' => 'message',
            'source' => ['userId' => $lineUserId],
            'message' => ['type' => 'text', 'text' => $text],
            'replyToken' => 'reply-token-1',
        ]]]);
        $this->call('POST', "/api/v1/line/webhook/{$campus->id}", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_LINE_SIGNATURE' => base64_encode(hash_hmac('sha256', $body, $secret, true)),
        ], $body)->assertOk();
    }

    private function lastReply(): string
    {
        $replies = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/message/reply'));

        return json_encode($replies->last()[0]->data()['messages'][0], JSON_UNESCAPED_UNICODE);
    }

    private function line(string $c): string
    {
        return 'U' . str_repeat($c, 32);
    }

    private function failText(): string
    {
        return "這個綁定碼已經不能用了，請向 {$this->campus->name} 索取新的 QR code。";
    }

    public function test_issue_returns_link_and_stores_only_the_hash(): void
    {
        $this->fakeLine();
        $student = $this->student();

        $res = $this->issue($student)->assertCreated();

        $url = $res->json('url');
        $this->assertStringContainsString('oaMessage', $url);
        $this->assertSame(1, preg_match('/%E7%B6%81%E5%AE%9A%E7%A2%BC%20([0-9A-Z]{16})$/', $url, $m));
        $row = PairingCredential::findOrFail($res->json('id'));
        $this->assertSame(hash('sha256', $m[1]), $row->token_hash);
        foreach ($row->getAttributes() as $value) {
            $this->assertStringNotContainsString($m[1], (string) $value);
        }
        $this->assertEqualsWithDelta(168 * 3600, now()->diffInSeconds($row->expires_at, false), 5);
        $this->issue($student, ['ttl_hours' => 100])->assertStatus(422);
        $this->issue($student, ['ttl_hours' => 24])->assertCreated();
    }

    public function test_list_reports_only_verified_recipients_at_the_students_current_campus(): void
    {
        Http::fake();
        $student = $this->student();
        $other = CampusFactory::new()->create();
        $headers = $this->hdr($this->director);
        $list = "/api/v1/students?branch_id={$this->campus->id}&per_page=";
        $binding = StudentLineBinding::create([
            'student_id' => $student->id, 'line_user_id' => $this->line('a'), 'campus_id' => $other->id,
            'bound_at' => now(), 'verified_at' => now(), 'verification_method' => 'contact_phone',
        ]);
        $this->getJson($list . 'all', $headers)->assertOk()->assertJsonPath('0.line_bound', false)
            ->assertJsonPath('0.can_issue_pairing_code', true)->assertJsonMissing(['line_user_id' => $this->line('a')]);
        $this->getJson($list . '25', $headers)->assertOk()->assertJsonPath('data.0.line_bound', false)
            ->assertJsonPath('data.0.can_issue_pairing_code', true);
        $this->getJson("/api/v1/students/{$student->id}", $headers)->assertOk()->assertJsonPath('line_bound', false);
        $bindings = fn () => $this->getJson("/api/v1/students/{$student->id}/line-bindings", $headers)->assertOk();
        $bindings()->assertJsonPath('bindings.0.can_receive_slip', false);
        $binding->update(['campus_id' => $student->CampusID, 'verified_at' => null]);
        $bindings()->assertJsonPath('bindings.0.can_receive_slip', false);
        $this->getJson($list . 'all', $headers)->assertOk()->assertJsonPath('0.line_bound', false);
        $binding->update(['verified_at' => now()]);
        $bindings()->assertJsonPath('bindings.0.can_receive_slip', true);
        $this->getJson($list . 'all', $headers)->assertOk()->assertJsonPath('0.line_bound', true);
        $this->getJson($list . '25', $headers)->assertOk()->assertJsonPath('data.0.line_bound', true);
        config(['feature_flags.values' => []]);
        $this->getJson($list . 'all', $headers)->assertOk()->assertJsonMissingPath('0.can_issue_pairing_code');
        config(['feature_flags.values' => ['FEATURE_PARENT_BINDING_PAIRING' => true]]);
        $student->update(['enable' => 0]);
        $this->getJson($list . '25', $headers)->assertOk()->assertJsonMissingPath('data.0.can_issue_pairing_code');
        $this->getJson("/api/v1/students/{$student->id}/line-bindings", $headers)->assertOk()->assertJsonMissingPath('can_issue_pairing_code');
        $this->assertSame(0, PairingCredential::count());
        Http::assertNothingSent();
    }

    public function test_student_list_keeps_pairing_and_verified_recipients_specific_to_each_row_and_branch(): void
    {
        Http::fake();
        $other = CampusFactory::new()->create();
        $bound = $this->student();
        $unbound = $this->student();
        $paused = $this->student();
        $paused->update(['enable' => 0]);
        $outside = $this->student($other);
        foreach ([[$bound, 'a', $this->campus], [$unbound, 'b', $other], [$outside, 'c', $other]] as [$pupil, $tag, $at]) {
            StudentLineBinding::create(['student_id' => $pupil->id, 'line_user_id' => $this->line($tag),
                'campus_id' => $at->id, 'bound_at' => now(), 'verified_at' => now(), 'verification_method' => 'contact_phone']);
        }
        $headers = $this->hdr($this->director);
        foreach (['all', '25'] as $limit) {
            $url = '/api/v1/students?per_page='.$limit;
            $result = $this->getJson($url, $headers)->assertOk();
            $rows = collect($limit === 'all' ? $result->json() : $result->json('data'))->keyBy('id');
            $this->assertCount(3, $rows);
            $this->assertFalse($rows->has($outside->id));
            $this->assertTrue($rows[$bound->id]['line_bound']);
            $this->assertFalse($rows[$unbound->id]['line_bound']);
            $this->assertTrue($rows[$unbound->id]['can_issue_pairing_code']);
            $this->assertArrayNotHasKey('can_issue_pairing_code', $rows[$paused->id]);
            foreach ($rows as $row) $this->assertArrayNotHasKey('line_user_id', $row);
            $this->getJson($url.'&branch_id='.$other->id, $headers)->assertForbidden();
        }
        $teacher = $this->userFor($this->campus, UserFactory::new()->teacher());
        // The teaching route permits the roster, never the QR action.
        $roster = $this->getJson('/api/v1/students?per_page=all', $this->hdr($teacher))->assertOk();
        $this->assertCount(3, $roster->json());
        foreach ($roster->json() as $row) {
            $this->assertArrayNotHasKey('can_issue_pairing_code', $row);
            $this->assertNotSame($outside->id, $row['id']);
        }
        $this->issue($unbound, [], $teacher)->assertForbidden();
        $this->getJson('/api/v1/students?per_page=25&branch_id='.$other->id, $this->hdr($teacher))->assertForbidden();
        $this->getJson("/api/v1/students/{$outside->id}/line-bindings", $headers)->assertForbidden();
        $this->assertSame(0, PairingCredential::count());
        Http::assertNothingSent();
    }


    public function test_pairing_rechecks_campus_before_external_lookup_and_under_the_student_lock(): void
    {
        $student = $this->student();
        $other = CampusFactory::new()->create();
        UserCampusFactory::new()->create(['UserID' => $this->director->id, 'CampusID' => $other->id, 'Approved' => true]);
        Http::fake(function () use ($student, $other) {
            Student::whereKey($student->id)->update(['CampusID' => $other->id]);

            return Http::response(['basicId' => '@abc123'], 200);
        });
        $this->issue($student, ['expected_campus_id' => 0])->assertUnprocessable();
        $this->issue($student, ['expected_campus_id' => $other->id])->assertStatus(409);
        $base = "/api/v1/students/{$student->id}/line-pairing-codes";
        $this->getJson("{$base}?expected_campus_id={$other->id}", $this->hdr($this->director))->assertStatus(409);
        $this->deleteJson("{$base}/8?expected_campus_id={$other->id}", [], $this->hdr($this->director))->assertStatus(409);
        Http::assertNothingSent();
        $this->issue($student, ['expected_campus_id' => $student->CampusID])->assertStatus(409);
        $this->assertSame(0, PairingCredential::count());
    }

    public function test_scope_role_and_flag_guards(): void
    {
        $this->fakeLine();
        $other = $this->student(CampusFactory::new()->create());
        $this->issue($other)->assertForbidden();

        $teacher = $this->userFor($this->campus, UserFactory::new()->teacher());
        $this->issue($this->student(), [], $teacher)->assertForbidden();

        config(['feature_flags.values' => []]);
        $this->issue($this->student())->assertNotFound();
        $this->assertSame(0, PairingCredential::count());
    }

    public function test_fifth_active_code_is_refused_and_inactive_codes_do_not_count(): void
    {
        $this->fakeLine();
        $student = $this->student();
        $base = ['student_id' => $student->id, 'campus_id' => $this->campus->id];
        PairingCredential::create($base + ['token_hash' => str_repeat('a', 64), 'expires_at' => now()->subMinute()]);
        PairingCredential::create($base + ['token_hash' => str_repeat('b', 64), 'expires_at' => now()->addDay(), 'used_at' => now()]);
        PairingCredential::create($base + ['token_hash' => str_repeat('c', 64), 'expires_at' => now()->addDay(), 'revoked_at' => now()]);

        for ($i = 0; $i < 4; $i++) {
            $this->issue($student)->assertCreated();
        }
        $this->issue($student)->assertStatus(422)->assertJsonPath('code', 'ACTIVE_CREDENTIAL_CAP');
    }

    public function test_list_hides_hash_and_revoking_another_students_code_is_404(): void
    {
        $this->fakeLine();
        $student = $this->student();
        $id = $this->issue($student)->json('id');

        $list = $this->getJson("/api/v1/students/{$student->id}/line-pairing-codes", $this->hdr($this->director))->assertOk();
        $this->assertSame(['created_at', 'expires_at', 'id'], collect($list->json('codes.0'))->keys()->sort()->values()->all());
        $this->assertStringNotContainsString('token_hash', $list->getContent());

        $stranger = $this->student();
        $this->deleteJson("/api/v1/students/{$stranger->id}/line-pairing-codes/{$id}", [], $this->hdr($this->director))->assertNotFound();
        $this->assertNull(PairingCredential::find($id)->revoked_at);
        $this->deleteJson("/api/v1/students/{$student->id}/line-pairing-codes/{$id}", [], $this->hdr($this->director))->assertOk();
        $this->assertNotNull(PairingCredential::find($id)->revoked_at);
    }

    public function test_bot_info_unavailable_gives_503_and_no_row(): void
    {
        $this->fakeLine(false);

        $this->issue($this->student())->assertStatus(503);
        $this->assertSame(0, PairingCredential::count());
    }

    public function test_no_code_when_the_webhook_could_not_answer_or_the_student_is_disabled(): void
    {
        $this->fakeLine();
        $this->issue(StudentFactory::new()->create(['CampusID' => $this->campus->id, 'enable' => 0]))->assertStatus(422);
        DB::table('Campus')->where('id', $this->campus->id)->update(['messaging_channel_secret' => null]);
        $this->issue($this->student())->assertStatus(503);
        $this->assertSame(0, PairingCredential::count());
    }

    public function test_scanning_one_childs_code_never_opens_a_sibling_who_shares_the_registered_phone(): void
    {
        config(['perfflags.multi_guardian_enabled' => true]);
        $this->fakeLine();
        [$child, $sibling] = $this->siblings('0911222333');

        $this->send($this->campus, $this->line('a'), '綁定碼 ' . $this->code($child));

        $this->assertSame([(int) $child->id], $this->reachable('a'));
        $this->assertNull(Guardian::where('phone_normalized', '0911222333')->sole()->line_user_id);
        $this->assertFalse(app(ParentGuardianAccessService::class)->lineMayAccessStudent($this->line('a'), (int) $sibling->id));
    }

    public function test_scanning_another_familys_code_keeps_the_scanners_own_phone(): void
    {
        config(['perfflags.multi_guardian_enabled' => true]);
        $this->fakeLine();
        [$own] = $this->siblings('0911222333');
        [$cousin] = $this->siblings('0955666777');
        $this->send($this->campus, $this->line('a'), "綁定 {$own->name} 0911222333");
        $this->assertContains((int) $own->id, $this->reachable('a'));

        $this->send($this->campus, $this->line('a'), '綁定碼 ' . $this->code($cousin));

        $this->assertSame('0911222333', Guardian::where('line_user_id', $this->line('a'))->sole()->phone_normalized);
        $this->assertContains((int) $cousin->id, $this->reachable('a'));
        $access = app(ParentGuardianAccessService::class);
        $this->assertTrue($access->phoneMayAccessStudent('0911222333', (int) $own->id));
        $this->assertFalse($access->phoneMayAccessStudent('0955666777', (int) $own->id));
    }

    public function test_one_line_scanning_two_families_does_not_join_them_for_phone_logins(): void
    {
        $this->fakeLine();
        foreach ([true, false] as $i => $multiGuardian) {
            config(['perfflags.multi_guardian_enabled' => $multiGuardian]);
            [$mine] = $this->siblings('091122233' . $i);
            [$other] = $this->siblings('095566677' . $i);
            foreach ([$mine, $other] as $student) {
                $this->send($this->campus, $this->line('d'), '綁定碼 ' . $this->code($student));
            }

            $login = $this->postJson('/api/v1/parent/login', ['Name' => $mine->name, 'Phone' => '091122233' . $i])->assertOk();
            $this->assertNull($login->json('students'));
            $dashboard = $this->getJson('/api/v1/parent/dashboard', ['Authorization' => 'Bearer ' . $login->json('token')])->assertOk();
            $this->assertNotContains((int) $other->id, array_column($dashboard->json('students') ?? [], 'id'));
            $this->postJson('/api/v1/parent/switch-student', ['student_id' => $other->id], ['Authorization' => 'Bearer ' . $login->json('token')])
                ->assertForbidden();
            $this->postJson('/api/v1/parent/login', ['Name' => $other->name, 'Phone' => '091122233' . $i])->assertNotFound();
        }
    }

    public function test_a_scan_after_a_transfer_keeps_the_phone_proof_of_the_old_binding(): void
    {
        $this->fakeLine();
        $student = $this->student();
        $binding = StudentLineBinding::create([
            'student_id' => $student->id, 'line_user_id' => $this->line('a'), 'campus_id' => CampusFactory::new()->create()->id,
            'bound_at' => now(), 'verified_at' => now(), 'verification_method' => 'contact_phone',
        ]);

        $this->send($this->campus, $this->line('a'), '綁定碼 ' . $this->code($student));

        $binding->refresh();
        $this->assertSame([(int) $this->campus->id, 'contact_phone'], [(int) $binding->campus_id, $binding->verification_method]);
    }

    public function test_a_relatives_scan_never_locks_out_the_registered_phone(): void
    {
        config(['perfflags.multi_guardian_enabled' => true]);
        $this->fakeLine();
        [$own] = $this->siblings('0911222333');
        $this->send($this->campus, $this->line('a'), "綁定 {$own->name} 0911222333");
        // Imported rows have a registered phone but no guardian row yet.
        $student = StudentFactory::new()->create(['CampusID' => $this->campus->id, 'enable' => 1, 'name' => '匯入生', 'parent_phone' => '0955666777']);

        $this->send($this->campus, $this->line('a'), '綁定碼 ' . $this->code($student));

        $this->assertFalse((bool) StudentGuardian::where('student_id', $student->id)->sole()->is_primary);
        $this->postJson('/api/v1/parent/login', ['Name' => '匯入生', 'Phone' => '0955666777'])->assertOk();
        $this->postJson('/api/v1/parent/login', ['Name' => '匯入生', 'Phone' => '0911222333'])->assertNotFound();
    }

    /** @return list<Student> two students whose shared registered phone is one phone-only guardian */
    private function siblings(string $phone): array
    {
        return array_map(function (int $i) use ($phone) {
            $student = StudentFactory::new()->create(['CampusID' => $this->campus->id, 'enable' => 1, 'parent_phone' => $phone, 'name' => '測試' . ['甲', '乙'][$i - 1] . substr($phone, -3)]);
            app(GuardianSyncService::class)->syncPrimaryFromStudent($student);

            return $student;
        }, [1, 2]);
    }

    /** @return list<int> */
    private function reachable(string $line): array
    {
        return app(ParentGuardianAccessService::class)->studentsForLineUser($this->line($line))->map(fn ($s) => (int) $s->id)->all();
    }

    public function test_lines_bindings_flag_key_only_when_flag_is_on(): void
    {
        $student = $this->student();
        $url = "/api/v1/students/{$student->id}/line-bindings";
        $this->getJson($url, $this->hdr($this->director))->assertJsonPath('can_issue_pairing_code', true);
        config(['feature_flags.values' => []]);
        $this->assertArrayNotHasKey('can_issue_pairing_code', $this->getJson($url, $this->hdr($this->director))->json());
    }

    public function test_webhook_binds_consumes_and_audits_without_the_raw_code(): void
    {
        $this->fakeLine();
        $student = $this->student();
        $code = $this->code($student);

        $this->send($this->campus, $this->line('a'), '綁定碼 ' . $code);

        $binding = StudentLineBinding::where('student_id', $student->id)->where('line_user_id', $this->line('a'))->firstOrFail();
        $this->assertSame('pairing_code', $binding->verification_method);
        $row = $this->row($code);
        $this->assertNotNull($row->used_at);
        $this->assertSame((int) $binding->id, (int) $row->binding_id);
        $this->assertStringContainsString('綁定成功', $this->lastReply());
        $this->assertTrue(DB::table('security_audit_events')->where('event_type', 'line.binding.created')->exists());
        foreach (['security_audit_events', 'parent_binding_attempts'] as $table) {
            $this->assertStringNotContainsString($code, json_encode(DB::table($table)->get()));
        }
    }

    public function test_replay_by_a_second_line_user_fails(): void
    {
        $this->fakeLine();
        $student = $this->student();
        $code = $this->code($student);
        $this->send($this->campus, $this->line('a'), '綁定碼 ' . $code);

        $this->send($this->campus, $this->line('b'), '綁定碼 ' . $code);

        $this->assertStringContainsString($this->failText(), $this->lastReply());
        $this->assertSame(1, StudentLineBinding::where('student_id', $student->id)->count());
    }

    public function test_losing_the_race_on_a_code_rolls_the_binding_back(): void
    {
        $this->fakeLine();
        $student = $this->student();
        $code = $this->code($student);
        // Another LINE user consumed the code between lookup and consume.
        $this->partialMock(LinePairingService::class, fn ($mock) => $mock->shouldReceive('consume')->once()->andReturn(false));

        $this->send($this->campus, $this->line('a'), '綁定碼 ' . $code);

        $this->assertStringContainsString($this->failText(), $this->lastReply());
        $this->assertSame(0, StudentLineBinding::where('student_id', $student->id)->count());
        $this->assertSame(0, DB::table('security_audit_events')->where('event_type', 'like', 'line.binding.%')->count());
        $this->assertNull($this->row($code)->used_at);
    }

    public function test_a_malformed_code_message_gets_no_reply_and_never_reaches_the_name_and_phone_flow(): void
    {
        $this->fakeLine();
        $student = $this->student();
        foreach (['綁定碼 ' . str_repeat('A', 15), '綁定碼 ' . str_repeat('A', 17)] as $text) {
            $this->send($this->campus, $this->line('a'), $text);
        }

        $this->assertCount(0, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/message/reply')));
        $this->assertSame(0, StudentLineBinding::where('student_id', $student->id)->count());
    }

    public function test_every_failure_gets_the_identical_reply(): void
    {
        $this->fakeLine();
        $student = $this->student();
        $expired = $this->code($student);
        $this->row($expired)->update(['expires_at' => now()->subMinute()]);
        $revoked = $this->code($student);
        $this->row($revoked)->update(['revoked_at' => now()]);

        $replies = [];
        foreach ([str_repeat('Z', 16), $expired, $revoked] as $i => $code) {
            $this->send($this->campus, $this->line('c'), '綁定碼 ' . $code);
            $replies[] = $this->lastReply();
        }

        $this->assertCount(1, array_unique($replies));
        $this->assertStringContainsString($this->failText(), $replies[0]);
        $this->assertSame(0, StudentLineBinding::count());
    }

    public function test_code_of_another_campus_fails_and_stays_unused(): void
    {
        $this->fakeLine();
        $code = $this->code($this->student());
        $campusB = CampusFactory::new()->create();

        $this->send($campusB, $this->line('a'), '綁定碼 ' . $code);

        $this->assertStringContainsString("這個綁定碼已經不能用了，請向 {$campusB->name} 索取新的 QR code。", $this->lastReply());
        $this->assertNull($this->row($code)->used_at);
        $this->assertSame(0, StudentLineBinding::count());
    }

    public function test_student_moved_or_disabled_after_issue_cannot_be_bound(): void
    {
        $this->fakeLine();
        $moved = $this->student();
        $disabled = $this->student();
        $movedCode = $this->code($moved);
        $disabledCode = $this->code($disabled);
        $moved->update(['CampusID' => CampusFactory::new()->create()->id]);
        $disabled->update(['enable' => 0]);

        foreach ([$movedCode, $disabledCode] as $code) {
            $this->send($this->campus, $this->line('a'), '綁定碼 ' . $code);
            $this->assertStringContainsString($this->failText(), $this->lastReply());
            $this->assertNull($this->row($code)->used_at);
        }
        $this->assertSame(0, StudentLineBinding::count());
    }

    public function test_already_bound_user_gets_noop_reply_and_code_is_kept(): void
    {
        $this->fakeLine();
        $student = $this->student();
        StudentLineBinding::create([
            'student_id' => $student->id, 'line_user_id' => $this->line('a'), 'campus_id' => $this->campus->id,
            'bound_at' => now(), 'verified_at' => now(), 'verification_method' => 'contact_phone',
        ]);
        $code = $this->code($student);

        $this->send($this->campus, $this->line('a'), '綁定碼 ' . $code);

        $this->assertStringContainsString('已經綁定過了', $this->lastReply());
        $this->assertNull($this->row($code)->used_at);
    }

    public function test_eleventh_attempt_in_ten_minutes_is_throttled(): void
    {
        $this->fakeLine();
        for ($i = 0; $i < 10; $i++) {
            $this->send($this->campus, $this->line('a'), '綁定碼 ' . str_repeat('Z', 16));
            $this->assertStringContainsString($this->failText(), $this->lastReply());
        }

        $this->send($this->campus, $this->line('a'), '綁定碼 ' . $this->code($this->student()));

        $this->assertStringContainsString('嘗試次數過多', $this->lastReply());
        $this->assertSame(0, StudentLineBinding::count());
    }

    public function test_flag_off_gives_the_same_failure_reply(): void
    {
        $this->fakeLine();
        $code = $this->code($this->student());
        config(['feature_flags.values' => []]);

        $this->send($this->campus, $this->line('a'), '綁定碼 ' . $code);

        $this->assertStringContainsString($this->failText(), $this->lastReply());
        $this->assertNull($this->row($code)->used_at);
    }

    public function test_lower_case_code_works(): void
    {
        $this->fakeLine();
        $student = $this->student();
        $code = $this->code($student);

        $this->send($this->campus, $this->line('a'), '綁定碼' . strtolower($code));

        $this->assertNotNull($this->row($code)->used_at);
        $this->assertSame(1, StudentLineBinding::where('student_id', $student->id)->count());
    }
}
