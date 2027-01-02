<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\BugReport;
use App\Models\BugReportComment;
use App\Models\BugReportStatusLog;
use App\Services\BugReportService;
use Database\Factories\CampusFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsMcpClient;
use Tests\TestCase;

/** #6223 v1: OAuth sign-in for the AI connector and its three read-only tools. */
class McpConnectorTest extends TestCase
{
    use BuildsMcpClient;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ai_mcp.enabled' => true]);
    }

    public function test_flag_off_answers_404_everywhere(): void
    {
        config(['ai_mcp.enabled' => false]);
        $this->getJson('/.well-known/oauth-authorization-server')->assertNotFound();
        $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertNotFound();
        $this->postJson('/oauth/register', ['redirect_uris' => [self::REDIRECT]])->assertNotFound();
        $this->get('/oauth/authorize?client_id=x')->assertNotFound();
        $this->postJson('/oauth/token', ['grant_type' => 'refresh_token'])->assertNotFound();
        $this->postJson('/mcp', $this->rpc('whoami'))->assertNotFound();
        $this->getJson('/mcp')->assertNotFound();
        $this->deleteJson('/mcp')->assertNotFound();
        $this->assertSame(0, DB::table('mcp_oauth_clients')->count());
        config(['ai_mcp.enabled' => true]);
        $this->getJson('/mcp')->assertStatus(405)->assertHeader('Allow', 'POST');
    }

    public function test_compiled_connector_routes_respect_the_flag_without_a_rebuild(): void
    {
        $router = app('router');
        $routes = new \Illuminate\Routing\RouteCollection();
        foreach ($router->getRoutes() as $route) {
            if ($route->uri() === 'mcp') {
                $copy = clone $route;
                $copy->prepareForSerialization();
                $routes->add($copy);
            }
        }
        $router->setCompiledRoutes($routes->compile());

        config(['ai_mcp.enabled' => false]);
        $this->getJson('/mcp')->assertNotFound();
        $this->deleteJson('/mcp')->assertNotFound();
        $this->postJson('/mcp', $this->rpc('whoami'))->assertNotFound();

        config(['ai_mcp.enabled' => true]);
        $this->getJson('/mcp')->assertStatus(405)->assertHeader('Allow', 'POST');
        $this->deleteJson('/mcp')->assertStatus(405)->assertHeader('Allow', 'POST');
        $this->postJson('/mcp', $this->rpc('whoami'))->assertUnauthorized()->assertHeader('WWW-Authenticate');
    }

    public function test_super_admin_can_discover_progress_but_only_read_own_reports_without_marking_them_seen(): void
    {
        $campus = CampusFactory::new()->create();
        $admin = $this->allowedUser('S', []);
        $other = $this->user('D', 'other');
        $sample = ['CampusID' => $campus->id, 'title' => 'sample', 'description' => 'sample', 'severity' => 'low', 'status' => 'resolved'];
        $own = BugReport::create($sample + ['reporter_user_id' => $admin->id]);
        BugReport::create(['status' => 'new', 'reporter_user_id' => $other->id] + $sample);
        BugReportComment::create(['bug_report_id' => $own->id, 'author_user_id' => $other->id,
            'body' => 'public reply', 'is_internal_note' => false, 'created_at' => now()]);
        $access = $this->connect($admin)['access_token'];
        $identity = $this->tool($access, 'whoami');
        $this->assertSame('super_admin', $identity['role']);
        $this->assertTrue($identity['all_campuses']);
        $this->assertContains($campus->id, array_column($identity['campuses'], 'id'));

        $this->assertSame(2, BugReportService::unreadBadgeCount($admin->id, 'super_admin', []));
        $reports = $this->tool($access, 'my_reports')['reports'];
        $this->assertSame(2, BugReportService::unreadBadgeCount($admin->id, 'super_admin', []));
        $this->assertSame([$own->id], array_column($reports, 'id'));
        $this->assertSame('resolved', $reports[0]['status']);
        $this->assertTrue(\App\Models\BugReportUserRead::where('user_id', $admin->id)->doesntExist());

        $list = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], $this->bearer($access))
            ->assertOk()->json('result.tools');
        $description = collect($list)->firstWhere('name', 'my_reports')['description'];
        $this->assertStringContainsString('logged_not_done', $description);
        $this->assertStringContainsString('已記錄', $description);
        $this->assertStringContainsString('待驗收', $description);
    }

    public function test_discovery_matches_the_generated_contract_and_accepts_composable_read_results(): void
    {
        $campus = CampusFactory::new()->create();
        $me = $this->allowedUser('D', [$campus->id]);
        BugReport::create(['CampusID' => $campus->id, 'reporter_user_id' => $me->id, 'title' => 'private',
            'description' => 'private', 'severity' => 'low', 'status' => 'resolved']);
        $headers = $this->bearer($this->connect($me)['access_token']);
        $list = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $headers)
            ->assertOk()->json('result.tools');
        $this->assertSame(['whoami', 'search_help', 'my_reports', 'director_day', 'director_briefing', 'find_available_slots', 'student_snapshot', 'leave_and_makeup_list', 'billing_status_lookup', 'exam_study_plan', 'director_secretary'], array_column($list, 'name'));
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('mcp:catalog', ['--json' => true]));
        $this->assertSame($list, json_decode(\Illuminate\Support\Facades\Artisan::output(), true, 512, JSON_THROW_ON_ERROR));
        // Clients can keep an earlier tools/list across releases (#6679). Today's schema validates
        // against today's data even after a breaking removal. Exercise the shipped required keys too.
        $published = [
            'whoami' => 'role all_campuses campuses',
            'search_help' => 'results',
            'my_reports' => 'has_more reports',
            'director_day' => 'branch_id date roll_call_total pending settled projected leave_requested rescheduled suspended ended_unmarked',
            'director_briefing' => 'branch_id date today_roll_call sessions_next_7d unpaid_active_courses stranded_sessions trust_score trust_status critical_count warning_count action_items links unpaid_bills awaiting_confirmation_bills',
            'find_available_slots' => 'branch_id date class_type requested_window truncated teachers calendar_link',
            'student_snapshot' => 'branch_id truncated students links',
            'leave_and_makeup_list' => 'branch_id from_date to_date counts truncated items links',
            'billing_status_lookup' => 'branch_id billing_period counts totals truncated items billing_link',
            'exam_study_plan' => 'branch_id as_of_date truncated students links',
            'director_secretary' => 'branch_id date coming_today renew_soon asked_not_scheduled asked_not_billed',
        ];
        $this->assertSame([], array_diff(array_keys($published), array_column($list, 'name')));
        $cases = [
            'whoami' => [],
            'search_help' => ['query' => '各科輪流排', 'limit' => 1],
            'my_reports' => ['limit' => 1],
            'director_day' => ['branch_id' => $campus->id],
            'director_briefing' => ['branch_id' => $campus->id],
            'find_available_slots' => ['branch_id' => $campus->id, 'date' => '2026-12-16'],
            'student_snapshot' => ['branch_id' => $campus->id, 'student_name' => '測試'],
            'leave_and_makeup_list' => ['branch_id' => $campus->id],
            'billing_status_lookup' => ['branch_id' => $campus->id, 'billing_period' => '2026-12'],
            'exam_study_plan' => ['branch_id' => $campus->id, 'student_name' => '測試'],
            'director_secretary' => ['branch_id' => $campus->id],
        ];
        foreach ($list as $tool) {
            $name = $tool['name'];
            $this->assertTrue($tool['annotations']['readOnlyHint']);
            $result = $this->postJson('/mcp', $this->rpc($name, $cases[$name]), $headers)->assertOk()->json('result');
            $this->assertFalse($result['isError']);
            $this->assertSame($result['structuredContent'], json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR));
            if (isset($published[$name])) {
                $this->assertSame([], array_values(array_diff(
                    explode(' ', $published[$name]),
                    array_keys($result['structuredContent']),
                )), "A cached $name output schema still requires these keys");
            }
            $instance = json_decode($result['content'][0]['text']);
            $schema = json_decode(json_encode($tool['outputSchema'], JSON_THROW_ON_ERROR));
            $validator = new \JsonSchema\Validator();
            $validator->validate($instance, $schema);
            $this->assertTrue($validator->isValid(), $name.' '.json_encode($validator->getErrors()));
        }
    }

    // #6223: a user's narrower question must never be answered with an unfiltered list.
    public function test_unsupported_filters_are_not_silently_dropped_or_audited_as_success(): void
    {
        $user = $this->allowedUser();
        $report = BugReport::create([
            'CampusID' => 1, 'reporter_user_id' => $user->id, 'title' => '測試意見',
            'description' => '測試說明', 'severity' => 'low', 'status' => 'new',
        ]);
        $access = $this->connect($user)['access_token'];
        $headers = $this->bearer($access);
        $cases = [
            ['my_reports', ['limit' => 1, 'status' => 'resolved']],
            ['my_reports', ['report_id' => $report->id + 1]],
            ['search_help', ['query' => '請假', 'semester' => 'sample-period']],
            ['whoami', ['branch_id' => 1]],
        ];
        foreach ($cases as [$tool, $arguments]) {
            $result = $this->postJson('/mcp', $this->rpc($tool, $arguments), $headers)
                ->assertOk()->json('result');
            $this->assertTrue($result['isError'], $tool);
            $this->assertArrayNotHasKey('structuredContent', $result);
            $this->assertStringContainsString('條件', $result['content'][0]['text']);
            $this->assertStringNotContainsString('sample-period', json_encode($result, JSON_THROW_ON_ERROR));
        }

        $events = DB::table('security_audit_events')->where('event_type', 'mcp.call')->orderBy('id')->get();
        $this->assertCount(count($cases), $events);
        foreach ($events as $event) {
            $this->assertSame('failure', $event->outcome);
            $meta = json_decode($event->metadata, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(0, $meta['result_bytes']);
            $this->assertContains($meta['arg_keys'] ?? '', ['', 'limit', 'query']);
            $this->assertStringNotContainsString('sample-period', $event->metadata);
            $this->assertStringNotContainsString('semester', $event->metadata);
        }

        // Transport metadata is distinct from a user's filter. Normal read and retry still work.
        $request = $this->rpc('my_reports', ['limit' => 1]);
        $request['params']['_meta'] = ['progressToken' => 'sample-progress'];
        $result = $this->postJson('/mcp', $request, $headers)->assertOk()->json('result');
        $this->assertFalse($result['isError']);
        $this->assertSame([$report->id], array_column($result['structuredContent']['reports'], 'id'));
        $this->assertSame('new', $result['structuredContent']['reports'][0]['status']);
    }

    public function test_the_discovered_input_contract_and_runtime_agree_on_extra_filters(): void
    {
        $headers = $this->bearer($this->connect($this->allowedUser())['access_token']);
        $payload = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $headers)
            ->assertOk()->getContent();
        $tools = json_decode($payload, false, flags: JSON_THROW_ON_ERROR)->result->tools;
        $this->assertSame(['whoami', 'search_help', 'my_reports', 'director_day', 'director_briefing', 'find_available_slots', 'student_snapshot', 'leave_and_makeup_list', 'billing_status_lookup', 'exam_study_plan', 'director_secretary'], array_column($tools, 'name'));
        foreach ($tools as $tool) {
            $schema = $tool->inputSchema;
            $this->assertFalse($schema->additionalProperties ?? true, $tool->name);
            $valid = match ($tool->name) {
                'search_help' => ['query' => '請假'],
                'director_day', 'director_briefing', 'leave_and_makeup_list', 'director_secretary' => ['branch_id' => 1],
                'find_available_slots' => ['branch_id' => 1, 'date' => '2026-12-16'],
                'student_snapshot', 'exam_study_plan' => ['branch_id' => 1, 'student_name' => '測試'],
                'billing_status_lookup' => ['branch_id' => 1, 'billing_period' => '2026-12'],
                default => [],
            };
            foreach ([false, true] as $extra) {
                $args = (object) ($valid + ($extra ? ['semester' => 'spring'] : []));
                $validator = new \JsonSchema\Validator();
                $validator->validate($args, $schema);
                $this->assertSame(!$extra, $validator->isValid(), $tool->name);
                $result = $this->postJson('/mcp', $this->rpc($tool->name, (array) $args), $headers)
                    ->assertOk()->json('result');
                $this->assertSame($extra, $result['isError']);
            }
        }
    }

    public function test_invalid_business_inputs_return_a_repairable_error_and_do_not_log_values(): void
    {
        $access = $this->connect($this->allowedUser())['access_token'];
        $badInputs = [
            ['search_help', []],
            ['search_help', ['query' => ['private-value']]],
            ['my_reports', ['limit' => 21]],
            ['my_reports', ['limit' => '2']],
            ['search_help', ['query' => '課務', 'limit' => true]],
        ];
        foreach ($badInputs as [$name, $args]) {
            $result = $this->postJson('/mcp', $this->rpc($name, $args), $this->bearer($access))->assertOk()->json('result');
            $this->assertTrue($result['isError']);
            $this->assertArrayNotHasKey('structuredContent', $result);
            $this->assertStringNotContainsString('private-value', json_encode($result, JSON_THROW_ON_ERROR));
        }
        $denied = DB::table('security_audit_events')->where('event_type', 'mcp.call')->where('outcome', 'failure')->get();
        $this->assertCount(count($badInputs), $denied);
        $this->assertStringNotContainsString('private-value', $denied->toJson());
    }

    public function test_empty_reads_are_successful_lists_distinct_from_tool_errors(): void
    {
        $headers = $this->bearer($this->connect($this->allowedUser())['access_token']);
        foreach ([['my_reports', [], 'reports'], ['search_help', ['query' => 'ZZ_NoSuchCard_6223'], 'results']] as [$tool, $input, $field]) {
            $result = $this->postJson('/mcp', $this->rpc($tool, $input), $headers)->assertOk()->json('result');
            $this->assertFalse($result['isError']);
            $expected = $tool === 'my_reports' ? ['has_more' => false, 'reports' => []] : [$field => []];
            $this->assertSame($expected, $result['structuredContent']);
            $this->assertSame($expected, json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR));
        }
    }

    public function test_catalog_reference_matches_the_approved_read_operations(): void
    {
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('mcp:catalog'));
        $this->assertSame(file_get_contents(base_path('../docs/REF_MCP_TOOLS.md')), \Illuminate\Support\Facades\Artisan::output(),
            'Regenerate from backend with php artisan mcp:catalog > ../docs/REF_MCP_TOOLS.md');
    }

    public function test_discovery_and_unauthenticated_call_challenge(): void
    {
        $this->getJson('/.well-known/oauth-authorization-server')->assertOk()
            ->assertJsonPath('code_challenge_methods_supported', ['S256'])->assertJsonPath('token_endpoint_auth_methods_supported', ['none']);
        $this->postJson('/mcp', $this->rpc('whoami'))->assertStatus(401)->assertHeader('WWW-Authenticate');
        // An ordinary app session token is not an AI-connector token.
        $user = $this->user('D');
        AuthToken::create(['user_id' => $user->id, 'token' => 'plain-session', 'expires_at' => now()->addDay()]);
        config(['ai_mcp.allowed_user_ids' => [$user->id]]);
        $this->postJson('/mcp', $this->rpc('whoami'), $this->bearer('plain-session'))->assertStatus(401);
    }

    public function test_registration_takes_https_and_localhost_redirects_only(): void
    {
        foreach (['https://ai.example.test/cb', 'http://claude.ai/cb', 'https://user:pw@claude.ai/cb', 'javascript:alert(1)', 'https://claude.ai/cb#frag', 'https://claude.ai.evil.test/cb', 'https://claude.ai/other', 'https://chatgpt.com/evil', 'https://chatgpt.com/connector/oauth/../../evil', 'https://chatgpt.com/connector/oauth/%2e%2e/%2e%2e/evil', 'https://chatgpt.com/connector/oauth/..%2F..%2Fevil', 'https://chatgpt.com/connector/oauth/x?next=https://evil.test', 'https://chatgpt.com/connector/oauth/', 'https://agent.meta.ai/', 'https://agent.meta.ai/api/hatch/oauth/callback/x', 'https://agent.meta.ai.evil.test/api/hatch/oauth/callback'] as $bad) {
            \Illuminate\Support\Facades\Cache::flush(); // more cases than the 10/min register limit; the limit itself is not under test here
            $this->postJson('/oauth/register', ['redirect_uris' => [$bad]])->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
        }
        $this->postJson('/oauth/register', ['client_name' => 'Desktop', 'redirect_uris' => ['http://127.0.0.1:8123/cb']])->assertCreated()
            ->assertJsonPath('token_endpoint_auth_method', 'none');
        $this->postJson('/oauth/register', ['redirect_uris' => [self::REDIRECT, 'https://chatgpt.com/connector/oauth/abc123', 'https://agent.meta.ai/api/hatch/oauth/callback']])->assertCreated();
    }

    public function test_removing_muse_registration_and_revoking_its_session_preserves_the_other_connector(): void
    {
        $user = $this->allowedUser();
        AuthToken::create(['user_id' => $user->id, 'token' => 'plain-session', 'expires_at' => now()->addDay()]);
        $callback = 'https://agent.meta.ai/api/hatch/oauth/callback';
        $other = $this->connect($user);
        $muse = $this->connect($user, $callback);
        $session = AuthToken::where('token', $muse['access_token'])->sole();

        config(['ai_mcp.redirect_urls' => array_values(array_diff(config('ai_mcp.redirect_urls'), [$callback]))]);
        $this->postJson('/oauth/register', ['redirect_uris' => [$callback]])->assertStatus(400);
        $this->deleteJson('/api/v1/me/security/sessions/' . $session->id, [], $this->bearer('plain-session'))
            ->assertOk()->assertJsonPath('revoked_count', 1);
        $this->assertDatabaseMissing('auth_tokens', ['id' => $session->id]);
        $this->assertDatabaseHas('security_audit_events', ['event_type' => 'mcp.session.revoked', 'outcome' => 'success']);
        $this->postJson('/mcp', $this->rpc('whoami'), $this->bearer($other['access_token']))->assertOk();
        $this->getJson('/api/v1/me/security', $this->bearer('plain-session'))->assertOk();
    }

    public function test_full_flow_and_tokens_are_listed_as_sessions_and_refuse_the_app_api(): void
    {
        $user = $this->allowedUser();
        $tokens = $this->connect($user);

        $this->assertSame('mcp', AuthToken::where('token', $tokens['access_token'])->value('scope'));
        $this->postJson('/mcp', $this->rpc('whoami'), $this->bearer($tokens['access_token']))->assertOk();
        // The connector token never works on the app's own routes.
        $this->getJson('/api/v1/accounting/settled-courses?branch_id=1', $this->bearer($tokens['access_token']))
            ->assertStatus(401)->assertJsonPath('code', 'token_scope_denied');
    }

    public function test_pkce_mismatch_is_refused_and_burns_the_code(): void
    {
        $user = $this->allowedUser();
        [$client, $verifier, $challenge] = $this->newClient();
        $code = $this->authorizeCode($client, $challenge, $user);

        $this->token(['grant_type' => 'authorization_code', 'client_id' => $client, 'code' => $code, 'redirect_uri' => self::REDIRECT,
            'code_verifier' => str_repeat('x', 64)])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        // The right verifier no longer helps: the code was spent by the failed try.
        $this->token(['grant_type' => 'authorization_code', 'client_id' => $client, 'code' => $code, 'redirect_uri' => self::REDIRECT,
            'code_verifier' => $verifier])->assertStatus(400);
        $this->assertSame(0, AuthToken::where('scope', 'mcp')->count());
    }

    public function test_code_is_single_use_and_reuse_revokes_what_it_made(): void
    {
        $user = $this->allowedUser();
        [$client, $verifier, $challenge] = $this->newClient();
        $code = $this->authorizeCode($client, $challenge, $user);
        $body = ['grant_type' => 'authorization_code', 'client_id' => $client, 'code' => $code, 'redirect_uri' => self::REDIRECT, 'code_verifier' => $verifier];

        $access = $this->token($body)->assertOk()->json('access_token');
        $this->token($body)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->postJson('/mcp', $this->rpc('whoami'), $this->bearer($access))->assertStatus(401);
    }

    public function test_wrong_redirect_is_refused_at_authorize_and_at_token(): void
    {
        $user = $this->allowedUser();
        [$client, $verifier, $challenge] = $this->newClient();
        $this->post('/oauth/authorize', $this->authParams($client, $challenge, ['redirect_uri' => 'https://evil.example.test/cb']) + $this->creds())
            ->assertStatus(400)->assertHeaderMissing('Location');

        $code = $this->authorizeCode($client, $challenge, $user);
        $this->token(['grant_type' => 'authorization_code', 'client_id' => $client, 'code' => $code, 'redirect_uri' => 'https://ai.example.test/other',
            'code_verifier' => $verifier])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_expired_code_is_refused(): void
    {
        $user = $this->allowedUser();
        [$client, $verifier, $challenge] = $this->newClient();
        $code = $this->authorizeCode($client, $challenge, $user);
        $this->travel(61)->seconds();
        $this->token(['grant_type' => 'authorization_code', 'client_id' => $client, 'code' => $code, 'redirect_uri' => self::REDIRECT,
            'code_verifier' => $verifier])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_plain_pkce_and_wrong_password_get_no_code(): void
    {
        $user = $this->allowedUser();
        [$client, , $challenge] = $this->newClient();
        // A bad request is an error page, never a redirect to the client before sign-in.
        $this->post('/oauth/authorize', $this->authParams($client, $challenge, ['code_challenge_method' => 'plain']) + $this->creds())
            ->assertStatus(400)->assertHeaderMissing('Location');
        $this->post('/oauth/authorize', $this->authParams($client, $challenge) + ['account' => $user->LoginName, 'password' => 'wrong', 'action' => 'allow'])
            ->assertStatus(401)->assertHeaderMissing('Location');
        $this->assertSame(0, DB::table('mcp_oauth_codes')->count());
    }

    public function test_user_not_on_the_allow_list_gets_no_code_and_loses_access_when_removed(): void
    {
        $outsider = $this->user('D', 'outsider');
        [$client, , $challenge] = $this->newClient();
        $this->post('/oauth/authorize', $this->authParams($client, $challenge) + ['account' => $outsider->LoginName, 'password' => 'pw-secret', 'action' => 'allow'])
            ->assertStatus(403)->assertHeaderMissing('Location');
        $this->assertSame(0, DB::table('mcp_oauth_codes')->count());

        $user = $this->allowedUser();
        $access = $this->connect($user)['access_token'];
        config(['ai_mcp.allowed_user_ids' => []]);
        $this->postJson('/mcp', $this->rpc('whoami'), $this->bearer($access))->assertForbidden();
        $this->assertDatabaseHas('security_audit_events', ['event_type' => 'mcp.call', 'outcome' => 'denied']);
    }

    public function test_revoked_token_stops_working_and_refresh_rotates(): void
    {
        $user = $this->allowedUser();
        [$client, $verifier, $challenge] = $this->newClient();
        $first = $this->token(['grant_type' => 'authorization_code', 'client_id' => $client, 'redirect_uri' => self::REDIRECT, 'code_verifier' => $verifier,
            'code' => $this->authorizeCode($client, $challenge, $user)])->assertOk()->json();

        // Access token expires after an hour; the refresh token still works once, and the old pair is gone.
        $this->travel(61)->minutes();
        $this->postJson('/mcp', $this->rpc('whoami'), $this->bearer($first['access_token']))->assertStatus(401);
        $second = $this->token(['grant_type' => 'refresh_token', 'client_id' => $client, 'refresh_token' => $first['refresh_token']])->assertOk()->json();
        $this->postJson('/mcp', $this->rpc('whoami'), $this->bearer($second['access_token']))->assertOk();

        // The user's own session list can revoke it.
        AuthToken::where('token', $second['access_token'])->delete();
        $this->postJson('/mcp', $this->rpc('whoami'), $this->bearer($second['access_token']))->assertStatus(401);
    }

    public function test_reused_refresh_token_is_theft_and_ends_every_connection(): void
    {
        $user = $this->allowedUser();
        [$client, $verifier, $challenge] = $this->newClient();
        $first = $this->token(['grant_type' => 'authorization_code', 'client_id' => $client, 'redirect_uri' => self::REDIRECT, 'code_verifier' => $verifier,
            'code' => $this->authorizeCode($client, $challenge, $user)])->assertOk()->json();
        $second = $this->token(['grant_type' => 'refresh_token', 'client_id' => $client, 'refresh_token' => $first['refresh_token']])->assertOk()->json();

        $this->token(['grant_type' => 'refresh_token', 'client_id' => $client, 'refresh_token' => $first['refresh_token']])->assertStatus(400);
        $this->assertSame(0, AuthToken::where('scope', 'mcp')->count());
        $this->postJson('/mcp', $this->rpc('whoami'), $this->bearer($second['access_token']))->assertStatus(401);
        $this->assertDatabaseHas('security_audit_events', ['event_type' => 'mcp.oauth.token', 'outcome' => 'denied']);
    }

    public function test_refresh_claim_is_atomic_when_another_request_wins_first(): void
    {
        $user = $this->allowedUser();
        [$client, $verifier, $challenge] = $this->newClient();
        $first = $this->token(['grant_type' => 'authorization_code', 'client_id' => $client, 'redirect_uri' => self::REDIRECT, 'code_verifier' => $verifier,
            'code' => $this->authorizeCode($client, $challenge, $user)])->assertOk()->json();
        $id = AuthToken::where('token', $first['access_token'])->value('id');

        // A parallel request rotates the row between our read and our update.
        $done = false;
        DB::listen(function ($q) use (&$done, $id) {
            if (!$done && str_contains($q->sql, 'prev_refresh_hash') && str_starts_with(strtolower($q->sql), 'select')) {
                $done = true;
                DB::table('auth_tokens')->where('id', $id)->update(['refresh_hash' => 'rotated-by-the-other-request']);
            }
        });
        $this->token(['grant_type' => 'refresh_token', 'client_id' => $client, 'refresh_token' => $first['refresh_token']])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->assertSame($first['access_token'], AuthToken::find($id)->token); // the loser issued nothing
    }

    public function test_expired_connection_with_live_refresh_is_listed_and_revocable(): void
    {
        $user = $this->allowedUser();
        $session = AuthToken::create(['user_id' => $user->id, 'token' => 'plain-session', 'expires_at' => now()->addDays(2)]);
        $first = $this->connect($user);
        $second = $this->connect($user);
        $this->travel(61)->minutes(); // both access tokens expired, refresh tokens alive

        $security = $this->getJson('/api/v1/me/security', $this->bearer('plain-session'))->assertOk()->json('data');
        $this->assertTrue($security['mcp']['eligible']);
        $this->assertSame(url('/mcp'), $security['mcp']['endpoint']);
        $this->assertSame(['whoami', 'search_help', 'my_reports', 'director_day', 'director_briefing', 'find_available_slots', 'student_snapshot', 'leave_and_makeup_list', 'billing_status_lookup', 'exam_study_plan', 'director_secretary'], array_column($security['mcp']['tools'], 'id'));
        $list = $security['active_sessions'];
        $ai = array_values(array_filter($list, fn ($s) => $s['device_label'] === 'AI 連線'));
        $this->assertSame('mcp', $ai[0]['scope']);
        $this->assertCount(2, $ai);

        $this->deleteJson('/api/v1/me/security/sessions/' . $ai[0]['token_id'], [], $this->bearer('plain-session'))->assertOk()->assertJsonPath('revoked_count', 1);
        $this->assertDatabaseHas('security_audit_events', ['event_type' => 'mcp.session.revoked', 'outcome' => 'success']);
        $this->postJson('/api/v1/me/security/logout-others', [], $this->bearer('plain-session'))->assertOk();
        $this->assertSame(0, AuthToken::where('scope', 'mcp')->count());
        $this->assertSame(1, AuthToken::where('id', $session->id)->count());
    }

    public function test_sign_in_page_cannot_be_framed_and_names_the_unverified_app(): void
    {
        [$client, , $challenge] = $this->newClient();
        $this->get('/oauth/authorize?' . http_build_query($this->authParams($client, $challenge)))->assertOk()
            ->assertHeader('X-Frame-Options', 'DENY')->assertHeader('Content-Security-Policy', "frame-ancestors 'none'")
            ->assertSee('未驗證的應用程式')->assertSee('claude.ai');
    }

    public function test_the_sign_in_page_lists_every_read_the_server_really_gives_each_role(): void
    {
        $lines = array_column((new \ReflectionClassConstant(\App\Mcp\StaffReadProduct::class, 'READS'))->getValue(), 5, 0);
        [$client, , $challenge] = $this->newClient();
        $html = $this->get('/oauth/authorize?' . http_build_query($this->authParams($client, $challenge)))->assertOk()->getContent();
        [$everyone, $directors] = explode('<h2>主任和管理員另外可以查', explode('<h2>每個帳號', $html)[1]);
        $campus = CampusFactory::new()->create();
        // Ask the running server, not the registry, what each role can call.
        $listed = [];
        foreach (['T', 'D', 'S'] as $type) {
            $access = $this->connect($this->allowedUser($type, [$campus->id]))['access_token'];
            $listed[$type] = array_column($this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $this->bearer($access))
                ->assertOk()->json('result.tools'), 'name');
        }
        $this->assertNotSame([], $listed['T']);
        foreach ($listed as $type => $names) {
            $shown = $type === 'T' ? $everyone : $everyone . $directors;
            $this->assertSame(count($names), substr_count($shown, '<li>'), $type);
            foreach ($names as $name) {
                $line = trim((string) ($lines[$name] ?? ''));
                $this->assertNotSame('', $line, "$name needs a line on the sign-in page");
                $this->assertStringContainsString('<li>' . e($line) . '</li>', $shown, "$type $name");
                $this->assertStringNotContainsString($name, $html);
            }
        }
        $this->assertCount(count($lines), array_unique($lines));
    }

    public function test_whoami_is_scoped_to_the_users_campuses(): void
    {
        $mine = CampusFactory::new()->create();
        $other = CampusFactory::new()->create();
        $user = $this->allowedUser('D', [$mine->id]);
        $out = $this->tool($this->connect($user)['access_token'], 'whoami');

        $this->assertSame('director', $out['role']);
        $this->assertSame([$mine->id], array_column($out['campuses'], 'id'));
        $this->assertNotContains($other->id, array_column($out['campuses'], 'id'));
    }

    public function test_every_call_is_audited_with_argument_names_only(): void
    {
        $access = $this->connect($this->allowedUser())['access_token'];
        $this->tool($access, 'whoami');

        $row = DB::table('security_audit_events')->where('event_type', 'mcp.call')->first();
        $meta = json_decode($row->metadata, true);
        $this->assertSame('success', $row->outcome);
        $this->assertSame('whoami', $meta['tool']);
        $this->assertGreaterThan(0, $meta['result_bytes']);
    }

    public function test_help_source_outage_is_not_an_empty_success(): void
    {
        $access = $this->connect($this->allowedUser())['access_token'];
        $base = base_path();
        try {
            // Simulate a runtime without the checked-out staff cards. Never move real files.
            $this->app->setBasePath($base.'/missing-staff-docs/backend');
            $failed = $this->postJson('/mcp', $this->rpc('search_help', ['query' => '請假']), $this->bearer($access))
                ->assertOk()->assertJsonPath('result.isError', true);
            $this->assertArrayNotHasKey('structuredContent', $failed->json('result'));
        } finally {
            $this->app->setBasePath($base);
        }
        $retry = $this->postJson('/mcp', $this->rpc('search_help', ['query' => 'ZZ_NoSuchCard_6223']), $this->bearer($access));
        $retry->assertOk()->assertJsonPath('result.isError', false)->assertJsonPath('result.structuredContent.results', []);
    }

    public function test_help_can_answer_from_valid_cards_when_cache_reads_and_writes_fail(): void
    {
        $request = \Illuminate\Http\Request::create('/');
        $request->attributes->set('auth_role', 'director');
        $help = app(\App\Services\StaffReads\SearchHelp::class);
        Cache::shouldReceive('get')->once()->andThrow(new \RuntimeException('read failed'));
        Cache::shouldReceive('put')->once()->andThrow(new \RuntimeException('write failed'));
        $reply = $help->read($request, ['query' => '各科輪流排', 'limit' => 1]);
        $this->assertCount(1, $reply['results']);
        $this->assertStringContainsString('各科輪流排', $reply['results'][0]['title'].' '.$reply['results'][0]['text']);
    }

    public function test_staff_help_distinguishes_an_incomplete_catalog_from_a_real_miss_and_recovers(): void
    {
        $headers = $this->bearer($this->connect($this->allowedUser())['access_token']);
        $base = base_path();
        $teacher = $this->connect($this->allowedUser('T'))['access_token'];
        $root = sys_get_temp_dir().'/alltrue-staff-cards-'.\Illuminate\Support\Str::uuid();
        $legacy = $root.'/docs/STAFF_UPDATES.yml';
        $current = $root.'/docs/staff-updates/topic.yml';
        $card = static fn (string $id, string $title): string => json_encode(['updates' => [[
            'id' => $id, 'published_at' => '2026-12-13', 'audiences' => ['director'], 'title' => $title,
            'summary' => '每週任務', 'items' => [['category' => 'improved', 'text' => '開啟清單']],
        ]]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $ask = fn (string $word) => $this->postJson('/mcp', $this->rpc('search_help', ['query' => $word]), $headers)->assertOk();
        try {
            mkdir($root.'/backend', 0700, true);
            mkdir(dirname($current), 0700, true);
            $this->app->setBasePath($root.'/backend');
            file_put_contents($legacy, $card('old', '複習進度'));
            foreach ([null, 'updates: [', 'updates: []', 'updates: [{title: 標題}]'] as $partial) {
                if ($partial !== null) {
                    file_put_contents($current, $partial);
                }
                $failure = $ask('新任務')->assertJsonPath('result.isError', true);
                $this->assertArrayNotHasKey('structuredContent', $failure->json('result'));
            }
            file_put_contents($current, $card('new', '新任務 0 項'));
            $ask('0')->assertJsonPath('result.isError', false)->assertJsonPath('result.structuredContent.results.0.title', '新任務 0 項');
            $ask('不存在')->assertJsonPath('result.isError', false)->assertJsonPath('result.structuredContent.results', []);
            $cacheKey = 'mcp.staff-updates.parsed-v1';
            $cached = Cache::get($cacheKey);
            $this->assertIsArray($cached);
            $this->assertCount(2, $cached['cards']);
            $this->assertSame(['revision', 'cards'], array_keys($cached));
            $this->assertStringNotContainsString('不存在', json_encode($cached, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            $this->assertSame([], $this->tool($teacher, 'search_help', ['query' => '新任務'])['results']);
            $this->assertSame($cached, Cache::get($cacheKey));

            // A new release can keep the same byte length and timestamp.
            $mtime = filemtime($current);
            file_put_contents($current, $card('new', '新任務 1 項'));
            touch($current, $mtime);
            $ask('新任務')->assertJsonPath('result.structuredContent.results.0.title', '新任務 1 項');
            $this->assertNotSame($cached['revision'], Cache::get($cacheKey)['revision']);
            file_put_contents($current, str_replace('director', 'teacher', $card('new', '新任務 1 項')));
            $ask('新任務')->assertJsonPath('result.structuredContent.results', []);
            $this->assertSame('新任務 1 項', $this->tool($teacher, 'search_help', ['query' => '新任務'])['results'][0]['title']);

            file_put_contents($current, 'updates: []');
            $ask('複習')->assertJsonPath('result.isError', true);
            file_put_contents($current, $card('new', '已復原'));
            $ask('已復原')->assertJsonPath('result.structuredContent.results.0.title', '已復原');
            unlink($legacy);
            $ask('複習')->assertJsonPath('result.isError', true);
        } finally {
            $this->app->setBasePath($base);
            (new \Illuminate\Filesystem\Filesystem())->deleteDirectory($root);
        }
    }

    public function test_director_answers_match_other_phrasings_respect_roles_and_reject_malformed_files(): void
    {
        $director = $this->connect($this->allowedUser())['access_token'];
        $teacher = $this->connect($this->allowedUser('T'))['access_token'];
        $base = base_path();
        $root = sys_get_temp_dir().'/alltrue-director-qa-'.\Illuminate\Support\Str::uuid();
        $answer = static fn (string $question, string $ask, string $status, string $body): string => "---\nquestion: {$question}\nasks:\n  - {$ask}\n"
            ."audiences: [director]\nscreen: calendar\nevidence:\n  - frontend/src/App.vue:1-2\nverified_at: \"2026-12-27\"\nstatus: {$status}\n---\n{$body}\n";
        $ask = fn (string $token, string $words) => $this->tool($token, 'search_help', ['query' => $words])['results'];
        try {
            mkdir($root.'/backend', 0700, true);
            mkdir($root.'/docs/staff-updates', 0700, true);
            mkdir($root.'/docs/director-qa', 0700, true);
            $card = json_encode(['updates' => [['id' => 'x', 'published_at' => '2026-12-13', 'audiences' => ['teacher'], 'title' => '其他更新',
                'summary' => '其他', 'items' => [['category' => 'improved', 'text' => '其他']]]]], JSON_THROW_ON_ERROR);
            file_put_contents($root.'/docs/STAFF_UPDATES.yml', $card);
            file_put_contents($root.'/docs/staff-updates/x.yml', $card);
            $this->app->setBasePath($root.'/backend');
            $this->assertSame([], $ask($director, '怎麼取消請假'));

            $file = $root.'/docs/director-qa/02-leave.md';
            $ready = $answer('怎麼取消請假？', '手滑把人按成沒來上課要怎麼救', 'ready', '可以，到行事曆點那堂課。');
            file_put_contents($file, $ready);
            file_put_contents($root.'/docs/director-qa/03-draft.md', $answer('教室鑰匙放哪裡？', '鑰匙不見了', 'draft', '還沒確認。'));
            $expected = [['title' => '怎麼取消請假？', 'date' => '2026-12-27', 'text' => '可以，到行事曆點那堂課。']];
            $this->assertSame($expected, $ask($director, '怎麼取消請假？'));
            $this->assertSame($expected, $ask($director, '手滑 沒來上課')); // literal words, found only in asks
            $this->assertSame($expected, $ask($director, '老師手滑按成沒來上課怎麼救')); // whole question, found only in asks
            $this->assertSame([], $ask($director, '教室鑰匙放哪裡？'));
            $this->assertSame([], $ask($director, '鑰匙不見了'));
            $this->assertSame([], $ask($teacher, '怎麼取消請假？'));

            $lookup = '如何查共用方案剩堂';
            $where = '要去哪裡看共用方案還有剩堂嗎';
            file_put_contents($root.'/docs/director-qa/balance.md', $answer($lookup, $where, 'ready', '開啟方案的堂數明細。'));
            foreach ([$lookup, $where] as $query) {
                $this->assertSame($lookup, $ask($director, $query)[0]['title'] ?? null, $query);
            }

            foreach ([
                'no front matter' => '可以。',
                'unknown status' => str_replace('status: ready', 'status: raedy', $ready),
                'no phrasings' => str_replace("asks:\n  - 手滑把人按成沒來上課要怎麼救", 'asks: []', $ready),
                'bad audience' => str_replace('[director]', '[parent]', $ready),
                'answer over 300 characters' => $ready.str_repeat('長', 300),
            ] as $case => $bad) {
                file_put_contents($file, $bad);
                $failed = $this->postJson('/mcp', $this->rpc('search_help', ['query' => '請假']), $this->bearer($director))->assertOk();
                $this->assertTrue($failed->json('result.isError'), $case);
            }
        } finally {
            $this->app->setBasePath($base);
            (new \Illuminate\Filesystem\Filesystem())->deleteDirectory($root);
        }
    }

    public function test_a_failed_tool_and_retry_have_independent_trace_ids_and_no_payload_in_the_audit(): void
    {
        $user = $this->allowedUser();
        $access = $this->connect($user)['access_token'];
        $clientId = (string) \Illuminate\Support\Str::uuid();
        $headers = $this->bearer($access) + ['X-Request-Id' => $clientId];
        $failOnce = true;
        DB::listen(function ($query) use (&$failOnce) {
            if ($failOnce && str_contains($query->sql, 'bug_reports')) {
                $failOnce = false;
                throw new \RuntimeException('private backend failure');
            }
        });
        $call = $this->rpc('my_reports');
        $failed = $this->postJson('/mcp', $call, $headers)->assertOk()->assertJsonPath('result.isError', true);
        $this->assertStringNotContainsString('private', $failed->getContent());
        $this->assertStringContainsString('原畫面', $failed->json('result.content.0.text'));
        $this->assertArrayNotHasKey('structuredContent', $failed->json('result'));
        $retry = $this->postJson('/mcp', $call, $headers)->assertOk()->assertJsonPath('result.isError', false);
        $bad = $this->postJson('/mcp', $this->rpc('search_help', ['query' => ['private question']]), $headers)
            ->assertOk()->assertJsonPath('result.isError', true);

        config(['ai_mcp.allowed_user_ids' => []]);
        $revoked = $this->postJson('/mcp', $call, $headers)->assertForbidden();
        $ids = [];
        foreach ([[$failed, 'read_failed'], [$retry, 'ok'], [$bad, 'invalid_input'], [$revoked, 'not_allowed']] as [$response, $reason]) {
            $id = $response->headers->get('X-Request-Id');
            $this->assertTrue(\Illuminate\Support\Str::isUuid($id));
            $this->assertNotSame($clientId, $id);
            $ids[] = $id;
            $event = DB::table('security_audit_events')->where('event_type', 'mcp.call')->where('correlation_id', $id)->sole();
            $this->assertStringNotContainsString('private', $event->metadata);
            $this->assertStringNotContainsString($access, $event->metadata);
            $meta = json_decode($event->metadata, true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame($reason, $meta['reason_code']);
            if ($response !== $revoked) {
                $this->assertSame(\App\Models\SecurityAuditEvent::ref('user', $user->id), $event->actor_ref);
                $this->assertIsInt($meta['duration_ms']);
                $this->assertGreaterThanOrEqual(0, $meta['duration_ms']);
            }
        }
        $this->assertCount(4, array_unique($ids));
    }

    public function test_usage_counts_attempts_separately_from_denials_and_unknown_business_outcomes(): void
    {
        $this->freezeTime();
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('mcp:usage'));
        $empty = json_decode(\Illuminate\Support\Facades\Artisan::output(), false, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('{}', json_encode($empty->tools));
        $this->assertSame('{}', json_encode($empty->gate_refusals));
        $event = static function (string $tool, string $outcome, array $meta, int $age = 1) {
            DB::table('security_audit_events')->insert([
                'event_type' => 'mcp.call', 'correlation_id' => (string) \Illuminate\Support\Str::uuid(),
                'occurred_at' => now()->subHours($age), 'outcome' => $outcome, 'retention_until' => now()->addDay(),
                'metadata' => json_encode(['tool' => $tool, 'arg_keys' => 'private-field'] + $meta, JSON_THROW_ON_ERROR),
            ]);
        };
        $event('my_reports', 'success', ['result_bytes' => 64, 'duration_ms' => 45]);
        $event('my_reports', 'success', ['result_bytes' => 16]); // historical row, no timer
        $event('my_reports', 'failure', ['duration_ms' => 15, 'reason_code' => 'invalid_input']);
        $event('my_reports', 'failure', ['duration_ms' => 60, 'reason_code' => 'read_failed']);
        $event('my_reports', 'success', ['duration_ms' => 999], 25);
        // Half-open window. Zero is a measurement, a missing value or invalid legacy value is not.
        $event('whoami', 'success', ['duration_ms' => 0, 'result_bytes' => 0], 24);
        $event('whoami', 'success', ['duration_ms' => 2, 'result_bytes' => 8]);
        $event('whoami', 'success', ['duration_ms' => 3, 'result_bytes' => 4]);
        $event('whoami', 'failure', ['duration_ms' => -7, 'result_bytes' => -4]);
        $event('whoami', 'failure', ['duration_ms' => '12', 'result_bytes' => '8']);
        $event('whoami', 'failure', ['duration_ms' => 999], 0);
        $event('private-tool', 'failure', ['reason_code' => 'private-description']);
        $event('private-tool', 'denied', ['reason_code' => 'no_campus']);
        $event('private-tool', 'denied', ['reason_code' => 'private-reason']);
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('mcp:usage'));
        $raw = \Illuminate\Support\Facades\Artisan::output();
        $this->assertStringNotContainsString('private', $raw);
        $report = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(now()->startOfSecond()->toIso8601String(), $report['before']);
        $this->assertSame(now()->startOfSecond()->subHours(24)->toIso8601String(), $report['since']);
        $this->assertSame([
            'attempts' => 5, 'successes' => 3, 'invalid_input' => 0, 'read_failed' => 0, 'other_failures' => 2,
            'timed' => 3, 'max_ms' => 3, 'result_bytes' => 12, 'mean_ms' => 1.67,
        ], $report['tools']['whoami']);
        $this->assertSame(['no_campus' => 1, 'other' => 1], $report['gate_refusals']);
        $this->assertSame([
            'attempts' => 4, 'successes' => 2, 'invalid_input' => 1, 'read_failed' => 1, 'other_failures' => 0,
            'timed' => 3, 'max_ms' => 60, 'result_bytes' => 80, 'mean_ms' => 40,
        ], $report['tools']['my_reports']);
        $this->assertSame(1, $report['tools']['other']['other_failures']);
        $this->assertNull($report['tools']['other']['mean_ms']);
        $this->assertNull($report['verified_tasks']);
        $this->assertNull($report['model_tokens']);
        $this->assertNull($report['model_cost']);
    }

    public function test_my_reports_returns_only_own_reports_without_text(): void
    {
        $me = $this->allowedUser('T');
        $someone = $this->user('T', 'someone');
        $mine = BugReport::create(['CampusID' => 1, 'reporter_user_id' => $me->id, 'title' => 'secret title', 'description' => 'secret body', 'severity' => 'low', 'status' => 'triaged']);
        $theirs = BugReport::create(['CampusID' => 1, 'reporter_user_id' => $someone->id, 'title' => 'other', 'description' => 'other', 'severity' => 'low', 'status' => 'new']);
        $staff = $this->user('S', 'staff');
        BugReportComment::create(['bug_report_id' => $mine->id, 'author_user_id' => $staff->id, 'body' => 'public reply', 'is_internal_note' => false, 'created_at' => now()]);
        BugReportComment::create(['bug_report_id' => $mine->id, 'author_user_id' => $staff->id, 'body' => 'internal', 'is_internal_note' => true, 'created_at' => now()->addHour()]);

        $raw = $this->postJson('/mcp', $this->rpc('my_reports'), $this->bearer($this->connect($me)['access_token']))->assertOk()->getContent();
        $out = json_decode(json_decode($raw, true)['result']['content'][0]['text'], true);

        $this->assertSame([$mine->id], array_column($out['reports'], 'id'));
        $this->assertSame('triaged', $out['reports'][0]['status']);
        $this->assertNotNull($out['reports'][0]['last_staff_reply_at']);
        $this->assertStringNotContainsString('secret', $raw);
        $this->assertNotContains($theirs->id, array_column($out['reports'], 'id'));
    }

    public function test_my_reports_counts_verified_support_from_the_same_account_but_not_a_personal_follow_up(): void
    {
        $campus = CampusFactory::new()->create();
        $admin = $this->allowedUser('S', []);
        $staff = $this->user('D', 'colleague');
        $report = BugReport::create(['CampusID' => $campus->id, 'reporter_user_id' => $admin->id,
            'title' => 'private title', 'description' => 'private details', 'severity' => 'low', 'status' => 'new']);
        // Clear only the separate new-submission badge before the public acknowledgement.
        BugReportService::markBugInboxSeenForSuperAdmin($admin->id);
        $this->assertSame(0, BugReportService::unreadBadgeCount($admin->id, 'super_admin', []));
        $access = $this->connect($admin)['access_token'];
        $comment = static fn (\App\Models\User $author, int $minutes, bool $internal = false) => BugReportComment::create([
            'bug_report_id' => $report->id, 'author_user_id' => $author->id, 'is_internal_note' => $internal,
            'body' => 'private identical words', 'created_at' => $report->created_at->copy()->addMinutes($minutes),
        ]);
        $ack = DB::transaction(static function () use ($comment, $report, $admin) {
            $ack = $comment($admin, 2);
            \App\Operations\Inapp\NativeInappCommentOrigin::recordAck($report, $ack);

            return $ack;
        });
        $mine = $comment($admin, 3);
        $comment($staff, 4, true);
        $origins = array_column(BugReportService::getDetail((int) $report->id)['comments'], 'origin', 'id');
        $this->assertSame([$ack->id => 'support', $mine->id => 'reporter'], $origins);
        $this->assertSame(1, BugReportService::unreadBadgeCount($admin->id, 'super_admin', []));

        $first = $this->tool($access, 'my_reports');
        $this->assertSame([$report->id], array_column($first['reports'], 'id'));
        $this->assertSame($ack->created_at->toIso8601String(), $first['reports'][0]['last_staff_reply_at']);
        $this->assertStringNotContainsString('private', json_encode($first, JSON_THROW_ON_ERROR));
        $this->assertSame($first, $this->tool($access, 'my_reports'));
        $this->assertSame(1, BugReportService::unreadBadgeCount($admin->id, 'super_admin', []));

        $comment($staff, 1);
        $this->assertSame($first, $this->tool($access, 'my_reports'));
        $latest = $comment($staff, 5);
        $this->assertSame($latest->created_at->toIso8601String(), $this->tool($access, 'my_reports')['reports'][0]['last_staff_reply_at']);
        $this->assertSame('new', $report->fresh()->status);
    }

    public function test_my_reports_keeps_public_evidence_on_its_own_case_across_page_and_batch_boundaries(): void
    {
        $campus = CampusFactory::new()->create();
        $admin = $this->allowedUser('S', []);
        $make = static fn () => BugReport::create(['CampusID' => $campus->id, 'reporter_user_id' => $admin->id,
            'title' => 'private title', 'description' => 'private case', 'severity' => 'low', 'status' => 'new']);
        $first = $make();
        $second = $make();
        $comment = ['author_user_id' => $admin->id, 'is_internal_note' => false, 'body' => 'same text',
            'created_at' => now()];
        BugReportComment::insert(array_fill(0, 100, ['bug_report_id' => $first->id] + $comment));
        $ack = DB::transaction(static function () use ($first, $comment) {
            $ack = BugReportComment::create(['bug_report_id' => $first->id, 'created_at' => now()->addMinute()] + $comment);
            \App\Operations\Inapp\NativeInappCommentOrigin::recordAck($first, $ack);

            return $ack;
        });
        BugReportComment::create(['bug_report_id' => $second->id, 'created_at' => now()->addMinutes(2)] + $comment);

        $access = $this->connect($admin)['access_token'];
        $one = $this->tool($access, 'my_reports', ['limit' => 1]);
        $this->assertTrue($one['has_more']);
        $this->assertSame([$second->id], array_column($one['reports'], 'id'));
        $this->assertNull($one['reports'][0]['last_staff_reply_at']);

        $both = $this->tool($access, 'my_reports', ['limit' => 2]);
        $this->assertFalse($both['has_more']);
        $this->assertSame([$second->id, $first->id], array_column($both['reports'], 'id'));
        $this->assertSame([null, $ack->created_at->toIso8601String()], array_column($both['reports'], 'last_staff_reply_at'));
        $this->assertStringNotContainsString('same text', json_encode($both, JSON_THROW_ON_ERROR));
    }

    public function test_user_without_an_approved_campus_gets_nothing_from_any_tool(): void
    {
        $me = $this->allowedUser('D', []);
        BugReport::create(['CampusID' => 1, 'reporter_user_id' => $me->id, 'title' => 'old', 'description' => 'old', 'severity' => 'low', 'status' => 'new']);
        $access = $this->connect($me)['access_token'];

        foreach (['my_reports', 'whoami', 'search_help'] as $tool) {
            $this->postJson('/mcp', $this->rpc($tool, $tool === 'search_help' ? ['query' => '還剩幾堂會提醒續課'] : []), $this->bearer($access))
                ->assertStatus(403)->assertJsonPath('message', 'No campus assigned. Contact administrator.');
        }

        $calls = DB::table('security_audit_events')->where('event_type', 'mcp.call')->where('actor_ref', \App\Models\SecurityAuditEvent::ref('user', $me->id))->get();
        $this->assertCount(3, $calls);
        foreach ($calls as $call) {
            $this->assertSame('denied', $call->outcome);
            $this->assertSame('no_campus', json_decode($call->metadata, true)['reason_code']);
            $this->assertStringNotContainsString('query', $call->metadata);
        }
    }

    public function test_my_reports_hides_a_left_campus_and_tells_recorded_from_closed(): void
    {
        $me = $this->allowedUser('D', [1]); // member of campus 1 only
        $kept = BugReport::create(['CampusID' => 1, 'reporter_user_id' => $me->id, 'title' => 'a', 'description' => 'a', 'severity' => 'low', 'status' => 'closed']);
        $left = BugReport::create(['CampusID' => 2, 'reporter_user_id' => $me->id, 'title' => 'b', 'description' => 'b', 'severity' => 'low', 'status' => 'new']);
        BugReportStatusLog::create(['bug_report_id' => $kept->id, 'changed_by' => $me->id, 'from_status' => 'triaged', 'to_status' => 'closed',
            'note' => BugReportService::CLOSED_AS_LOGGED_NOTE . ' {"kind":"suggestion"}', 'created_at' => now()]);

        $out = $this->tool($this->connect($me)['access_token'], 'my_reports');

        $this->assertSame([$kept->id], array_column($out['reports'], 'id'));
        $this->assertTrue($out['reports'][0]['logged_not_done']); // written down, not built: not plain "closed"
        $this->assertNotContains($left->id, array_column($out['reports'], 'id'));
    }

    public function test_director_can_check_progress_and_look_up_the_next_step_without_dismissing_the_inbox(): void
    {
        $campus = CampusFactory::new()->create();
        $this->freezeTime();
        $director = $this->allowedUser('D', [$campus->id]);
        $staff = $this->user('S', 'staff');
        $sample = ['CampusID' => $campus->id, 'reporter_user_id' => $director->id, 'title' => 'private title',
            'description' => 'private details', 'severity' => 'low'];
        $pending = BugReport::create(['status' => 'resolved'] + $sample);
        $recorded = BugReport::create(['status' => 'closed'] + $sample);
        BugReportStatusLog::create(['bug_report_id' => $recorded->id, 'changed_by' => $staff->id,
            'from_status' => 'triaged', 'to_status' => 'closed', 'created_at' => now(),
            'note' => BugReportService::CLOSED_AS_LOGGED_NOTE . ' {"kind":"suggestion"}']);
        BugReportComment::create(['bug_report_id' => $pending->id, 'author_user_id' => $staff->id,
            'body' => 'private reply', 'is_internal_note' => false, 'created_at' => now()]);
        $headers = $this->bearer($this->connect($director)['access_token']);
        $tools = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $headers)
            ->assertOk()->json('result.tools');
        $names = array_column($tools, 'name');
        $this->assertContains('my_reports', $names);
        $this->assertContains('search_help', $names);

        // 「我上次反映的處理好了嗎？」 A partial page is evidence about these rows only.
        $recent = $this->postJson('/mcp', $this->rpc('my_reports', ['limit' => 1]), $headers)
            ->assertOk()->json('result.structuredContent');
        $this->assertTrue($recent['has_more']);
        $this->assertSame($recorded->id, $recent['reports'][0]['id']);
        $this->assertTrue($recent['reports'][0]['logged_not_done']);
        $this->assertSame('closed', $recent['reports'][0]['status']);
        $this->assertSame($recent, $this->postJson('/mcp?page=2', $this->rpc('my_reports', ['limit' => 1]), $headers)
            ->assertOk()->json('result.structuredContent'));

        // 「已記錄是什麼意思？還有要我確認的嗎？」 Follow the same terminology as the staff card.
        $guide = $this->postJson('/mcp', $this->rpc('search_help', ['query' => '已記錄未做']), $headers)
            ->assertOk()->json('result.structuredContent.results');
        $this->assertStringContainsString('已記錄，還沒做', implode(' ', array_column($guide, 'text')));
        $full = $this->postJson('/mcp', $this->rpc('my_reports'), $headers)
            ->assertOk()->json('result.structuredContent');
        $this->assertFalse($full['has_more']);
        $this->assertStringNotContainsString('private', json_encode($full, JSON_THROW_ON_ERROR));
        $this->assertSame([$pending->id], collect($full['reports'])->where('status', 'resolved')->pluck('id')->all());
        $this->assertTrue(\App\Models\BugReportUserRead::where('user_id', $director->id)->doesntExist());

        // The app intentionally marks this inbox as seen. Compare once, after checking the read-only result.
        AuthToken::create(['user_id' => $director->id, 'token' => 'app-progress', 'expires_at' => now()->addHour()]);
        $app = $this->getJson('/api/v1/bugs?branch_id='.$campus->id, $this->bearer('app-progress'))->assertOk()->json('data');
        $fields = static fn ($row) => [$row['id'], $row['status'], $row['logged_not_done'], $row['created_at'], $row['updated_at']];
        $this->assertSame(array_map($fields, $app), array_map($fields, $full['reports']));
        $this->assertTrue(\App\Models\BugReportUserRead::where('user_id', $director->id)->exists());
        $this->getJson('/api/v1/bugs?branch_id='.$campus->id.'&per_page=1&page=2', $this->bearer('app-progress'))
            ->assertOk()->assertJsonPath('current_page', 2)->assertJsonPath('data.0.id', $pending->id);
    }

    public function test_search_help_uses_visible_cards_to_answer_questions_without_guessing_a_live_count(): void
    {
        $director = $this->connect($this->allowedUser())['access_token'];
        $teacher = $this->connect($this->allowedUser('T'))['access_token'];
        $ask = fn (string $token, string $question) => $this->tool($token, 'search_help', [
            'query' => $question, 'limit' => 1,
        ])['results'];

        $directorCard = $ask($director, '預排課會算進點名進度嗎？');
        $this->assertCount(1, $directorCard);
        // A newer release may explain the same rule. Check its source, and keep testing the original title.
        $original = '今日課表分開顯示預排和點名';
        $this->assertSame($original, $ask($director, $original)[0]['title']);
        $this->assertSame($directorCard, $ask($director, $directorCard[0]['title']));
        $this->assertStringContainsString('預排', $directorCard[0]['text']);
        $this->assertStringContainsString('不計入點名進度', $directorCard[0]['text']);
        $this->assertNotEmpty($directorCard[0]['date']);
        $this->assertSame($directorCard, $ask($director, '預排課會算進點名進度嗎。'));

        $teacherCard = $ask($teacher, '老師在哪裡核對預排課？');
        $this->assertStringContainsString('點名頁', $teacherCard[0]['text']);
        $this->assertNotContains($directorCard[0]['title'], array_column($ask($teacher, '預排課會算進點名進度嗎？'), 'title'));
        $renewalThreshold = $ask($director, '學生剩幾堂時會跳出續課提醒');
        $this->assertCount(1, $renewalThreshold);
        $this->assertStringContainsString('剩 2 堂以下', $renewalThreshold[0]['text']);
        $this->assertStringContainsString('系統不會自動通知家長', $renewalThreshold[0]['text']);
        $this->assertSame([], $ask($teacher, '學生剩幾堂時會跳出續課提醒'));
        $this->assertSame([], $ask($director, '今天還有幾堂沒點名？'));
        $this->assertSame([], $ask($director, '請問學校營養午餐怎麼退費？'));
        $this->assertSame([], $ask($director, '預排課能不能寄放腳踏車？'));
        $this->assertSame([], $ask($director, '點名點名點名點名？'));
        $this->assertSame([], $ask($director, 'XYZ_404預排課會算進點名進度嗎？'));
        $shared = $ask($director, '各科輪流排')[0]['text'];
        $this->assertStringContainsString('依日期輪流', $shared);
        $this->assertStringContainsString('「預覽各科排課」', $shared);
        $this->assertStringContainsString('「重排未來課程」', $shared);
        $this->assertStringNotContainsString('按「各科輪流排」', $shared);
        $this->assertStringContainsString('新批次另排課', $shared);
    }

    public function test_director_help_distinguishes_course_procedures_from_live_requests(): void
    {
        $director = $this->connect($this->allowedUser())['access_token'];
        $ask = fn (string $query) => $this->tool($director, 'search_help', ['query' => $query, 'limit' => 1])['results'];

        foreach ([
            '共用方案還有37堂卻不能再排另一科，怎麼看未來安排' => ['多科共用方案不用轉科', '「預覽各科排課」', '「重排未來課程」'],
            '已付清的單科剩堂怎麼換科' => ['按金額換算', '餘額留在原科', '暫停中可轉', '已結案不能轉', '已開始未點名', '最多排回剩餘堂數', '待同步', '試算通過'],
            '暫停中還有剩堂可以結案嗎' => ['放棄剩堂', '結束課程（不再續課）', '恢復課程'],
            '已結案可以再續課嗎' => ['「續課」'],
            '不續課的合約有欠費，如何收款' => ['未繳', '要收就按「登記收款」', '帳單與收款'],
            '合約有欠費怎麼改成不收' => ['改成不收', '填原因', '已有收款紀錄不能改成不收'],
            '已結案的欠款要怎麼改成不收' => ['帳務中心', '填原因', '已有收款紀錄不能改成不收', '月底結算'],
            '固定課表有排課但老師找不到待點名的課' => ['預排待核對', '今日已標記狀態堂次', '不要重複點名'],
            '已取消的堂次還有扣堂紀錄，要怎麼核對' => ['查看上課紀錄', '先不要重排'],
        ] as $query => $directions) {
            $answer = $ask($query);
            $this->assertCount(1, $answer);
            foreach ($directions as $direction) {
                $this->assertStringContainsString($direction, $answer[0]['text']);
            }
        }

        foreach (['REF_927 共用方案還剩37堂卻排不進另一科', '共用方案還剩37堂卻排不進另一科，單號39471'] as $query) {
            $this->assertSame([], $ask($query));
        }
    }

    public static function remainingLessonQuestions(): array
    {
        return [
            ['怎麼找還剩幾堂就快上完的學生', ['怎麼找出快上完的學生，提前通知繳費？']],
            ['剩餘幾堂才算快上完', ['怎麼找出快上完的學生，提前通知繳費？']],
            ['學生剩幾堂算快上完？', ['怎麼找出快上完的學生，提前通知繳費？']],
            ['剩幾堂要通知家長繳費？', ['怎麼找出快上完的學生，提前通知繳費？']],
            ['請問 學生 剩下多少堂 該提醒家長繳費？', ['怎麼找出快上完的學生，提前通知繳費？']],
            ['課程剩下幾堂需要通知家長續課呢？', ['怎麼找出快上完的學生，提前通知繳費？']],
            ['還剩幾堂就算快上完', ['怎麼找出快上完的學生，提前通知繳費？']],
            ['剩幾堂時會提醒繳費？', ['怎麼找出快上完的學生，提前通知繳費？']],
            ['剩餘幾堂要續課？', ['怎麼找出快上完的學生，提前通知繳費？']],
            ['剩幾堂要通知續課', ['怎麼找出快上完的學生，提前通知繳費？']],
            ['還剩幾堂會提醒續課', ['怎麼找出快上完的學生，提前通知繳費？']],
            ['學生剩幾堂時會跳出續課提醒', ['怎麼找出快上完的學生，提前通知繳費？']],
            ['請問 課程剩下多少堂時會顯示續課提醒？', ['怎麼找出快上完的學生，提前通知繳費？']],
            ['合約還有幾堂沒上要怎麼結案', ['課上完了怎麼結案？不續報怎麼結案？']],
            ['還有幾堂沒上，不續報怎麼結案', ['課上完了怎麼結案？不續報怎麼結案？']],
            ['還有剩堂要怎麼結束課程', ['課上完了怎麼結案？不續報怎麼結案？']],
            ['剩下幾堂沒上要怎麼結案', ['課上完了怎麼結案？不續報怎麼結案？']],
            ['暫停中還有剩堂可以結案嗎', ['課上完了怎麼結案？不續報怎麼結案？']],
            ['還有剩堂不想上了可以結案嗎', ['課上完了怎麼結案？不續報怎麼結案？']],
            ['剩餘堂數可以結束課程嗎', ['課上完了怎麼結案？不續報怎麼結案？']],
            ['暫停的課程可以直接結案嗎', ['課上完了怎麼結案？不續報怎麼結案？']],
            ['有剩堂不再續報要如何結束課程', ['課上完了怎麼結案？不續報怎麼結案？']],
            ['合約還有剩堂可以不續課嗎', ['課上完了怎麼結案？不續報怎麼結案？']],
            ['同科不需要跨科轉用，要怎麼結束課程', ['課上完了怎麼結案？不續報怎麼結案？']],
            ['課程不能跨科轉用，要怎麼結束課程', ['課上完了怎麼結案？不續報怎麼結案？']],
            ['不打算轉科，剩下的堂數怎麼結案', ['課上完了怎麼結案？不續報怎麼結案？']],
            ['不想換科，只想結束課程', ['課上完了怎麼結案？不續報怎麼結案？']],
            ['不用跨科轉用，要如何結案', ['課上完了怎麼結案？不續報怎麼結案？']],
            ['不打算換科，剩下的堂數如何結案', ['課上完了怎麼結案？不續報怎麼結案？']],
            ['不想轉科，只想結束課程要按哪裡', ['課上完了怎麼結案？不續報怎麼結案？']],
            ['課程剩堂無法轉科要如何結束課程', ['課上完了怎麼結案？不續報怎麼結案？']],
            ['剩下的堂數要如何轉給另一科', ['一科買的堂數可以給另一科用嗎？']],
            ['剩下的堂數怎麼轉科', ['一科買的堂數可以給另一科用嗎？', '暫停的課也能跨科轉用']],
            ['暫停中還有剩堂不能跨科轉用，可以結案嗎', ['課上完了怎麼結案？不續報怎麼結案？']],
            ['跨科轉用後要怎麼結案', ['課上完了怎麼結案？不續報怎麼結案？']],
            // When both actions are requested, the better wording match can be either card.
            ['有剩堂要跨科轉用還是結束課程', ['課上完了怎麼結案？不續報怎麼結案？']],
            ['還有剩堂要怎麼結案，還是可以跨科轉用', ['課上完了怎麼結案？不續報怎麼結案？']],
            ['還有剩堂可以跨科轉用嗎，還是結案', ['一科買的堂數可以給另一科用嗎？']],
            ['還有剩堂可以不結案而轉科嗎', ['一科買的堂數可以給另一科用嗎？']],
            ['課程不續課了，帳務中心還有欠款怎麼收', ['暫停的學生為什麼還在收款名單？']],
            ['課程不續課了，還有欠款怎麼收', ['暫停的學生為什麼還在收款名單？']],
            ['不續課了，合約有欠費如何收款', ['「等你確認」和「等你確認收款」差在哪？']],
            ['合約有欠費，課已結束要如何收款', ['「等你確認」和「等你確認收款」差在哪？']],
            ['已結案可以再續課嗎', ['課上完了怎麼結案？不續報怎麼結案？', '已結案的課改用續課繼續上']],
            ['暫停中還有剩堂可以跨科轉用嗎', ['一科買的堂數可以給另一科用嗎？']],
            ['已結案的剩堂能轉給另一科嗎', ['一科買的堂數可以給另一科用嗎？']],
            ['已結案還能跨科轉用嗎', ['一科買的堂數可以給另一科用嗎？']],
            ['單科剩幾堂可以轉給另一科', ['一科買的堂數可以給另一科用嗎？']],
            ['提醒要續課但另一份合約還有幾堂，為什麼', ['提醒要續課，但同科目還有剩堂，為什麼？']],
            ['家長端會不會顯示還剩幾堂', ['家長端看得到孩子上了幾堂、哪幾天嗎？']],
            ['英文還有8堂，可是數學不能再排', ['一科買的堂數可以給另一科用嗎？']],
            ['國文剩3堂，英文排不進去', ['一科買的堂數可以給另一科用嗎？']],
            ['另一科剩7堂，轉分校不能轉', ['學生跨分校調課、補課被擋，怎麼辦？']],
            ['數學還有3堂，數學怎麼不能再排', ['明明有空位卻顯示已滿或已有排課，怎麼查？']],
            ['數學還有4堂，數學怎麼排不進去', ['明明有空位卻顯示已滿或已有排課，怎麼查？']],
            ['自然剩7堂，理化排不進去', ['一科買的堂數可以給另一科用嗎？']],
            ['英文還有8堂，數學不能再排，單號123456', [null]],
            ['月結學生還有3堂排不進去', ['明明有空位卻顯示已滿或已有排課，怎麼查？']],
            ['月結學生還有三堂排不進去', ['明明有空位卻顯示已滿或已有排課，怎麼查？']],
            ['國文還有4堂，這科排不進去', ['明明有空位卻顯示已滿或已有排課，怎麼查？']],
            ['英文課還剩兩堂，這一科怎麼不能再排', ['明明有空位卻顯示已滿或已有排課，怎麼查？']],
            ['數學剩下十二堂，數學排不進去', ['明明有空位卻顯示已滿或已有排課，怎麼查？']],
            ['學生還有剩堂，為什麼排不進去', ['明明有空位卻顯示已滿或已有排課，怎麼查？']],
            ['還剩 8 堂，無法排課', ['明明有空位卻顯示已滿或已有排課，怎麼查？']],
            ['明明還有三堂，系統一直排不進去', ['明明有空位卻顯示已滿或已有排課，怎麼查？']],
            ['同一科還剩七堂，系統不讓我排', ['明明有空位卻顯示已滿或已有排課，怎麼查？']],
            ['國文還有四堂，英文排不進去', ['一科買的堂數可以給另一科用嗎？']],
            ['國文這科還有四堂，英文排不進去', ['一科買的堂數可以給另一科用嗎？']],
            ['國文還有四堂，英文這科排不進去', ['一科買的堂數可以給另一科用嗎？']],
            ['數學課程還有剩堂想轉英文，但英文不能再排', ['一科買的堂數可以給另一科用嗎？']],
            ['數學課程還有剩堂，但英文不能再排', ['一科買的堂數可以給另一科用嗎？']],
            // The target can follow 排, and the person doing the scheduling is not the target.
            ['數學還有四堂，卻無法排英文', ['一科買的堂數可以給另一科用嗎？']],
            ['英文還有八堂，不能再排數學', ['一科買的堂數可以給另一科用嗎？']],
            ['數學課程還有剩堂，但怎麼排不進去英文', ['一科買的堂數可以給另一科用嗎？']],
            ['同一科還有三堂，為什麼老師無法再排課', ['明明有空位卻顯示已滿或已有排課，怎麼查？']],
            ['英文還有八堂，但今天無法再排', ['明明有空位卻顯示已滿或已有排課，怎麼查？']],
            ['國文還有四堂，明天排不進去', ['明明有空位卻顯示已滿或已有排課，怎麼查？']],
            ['英文還有三堂，我不能再排', ['明明有空位卻顯示已滿或已有排課，怎麼查？']],
            ['英文還有八堂，不能再排英文', ['明明有空位卻顯示已滿或已有排課，怎麼查？']],
            ['英文還有八堂，不能再排同一科', ['明明有空位卻顯示已滿或已有排課，怎麼查？']],
            ['月結學生國文還有三堂，英文排不進去', ['一科買的堂數可以給另一科用嗎？']],
            ['月結學生還有三堂，另一科排不進去', ['一科買的堂數可以給另一科用嗎？']],
            ['REF_927 國文還有四堂，這科排不進去', [null]],
            ['剩5堂不能轉分校', ['學生跨分校調課、補課被擋，怎麼辦？']],
            ['學生還有8堂不能再排，因為超排了', ['「超排」是什麼？怎麼處理？']],
            // Everyday questions that mention a count but ask what to do.
            ['還有幾堂沒點名要去哪裡補', ['下課後漏點名，去哪裡補登']],
            ['還有幾堂沒點名，要在哪裡補登', ['下課後漏點名，去哪裡補登']],
            ['學生剩幾堂會通知家長', ['怎麼找出快上完的學生，提前通知繳費？']],
            ['剩幾堂會自動通知家長嗎', ['怎麼找出快上完的學生，提前通知繳費？']],
            ['還剩2堂為什麼沒出現在續課提醒', ['提醒要續課，但同科目還有剩堂，為什麼？']],
            ['還剩2堂為什麼一直提醒要續課', ['提醒要續課，但同科目還有剩堂，為什麼？']],
            // A step that has not happened is background, not the request.
            ['取消的課還在扣堂', ['「堂數待對帳／需核對」要核對什麼、去哪裡核對？']],
            ['未結案的課程被取消了，堂數沒有補回來怎麼核對', ['「堂數待對帳／需核對」要核對什麼、去哪裡核對？']],
            ['課程未結案，合約有欠費要如何收款', ['「等你確認」和「等你確認收款」差在哪？']],
            ['課程還未跨科轉用，為什麼取消後堂數沒有補回來', ['「堂數待對帳／需核對」要核對什麼、去哪裡核對？']],
            ['課程未跨科轉用，為什麼還在未繳名單', ['已經收款了，為什麼還顯示未繳？']],
        ];
    }

    #[DataProvider('remainingLessonQuestions')]
    public function test_remaining_lesson_questions_return_relevant_help_or_abstain(string $query, array $titles): void
    {
        $director = $this->connect($this->allowedUser())['access_token'];
        $results = $this->tool($director, 'search_help', ['query' => $query, 'limit' => 1])['results'];
        $this->assertContains($results[0]['title'] ?? null, $titles, $query);
    }

    public function test_search_help_keeps_spaced_chinese_questions_together_without_changing_keyword_search(): void
    {
        $director = $this->connect($this->allowedUser())['access_token'];
        $ask = fn (string $query) => $this->tool($director, 'search_help', ['query' => $query, 'limit' => 2])['results'];

        $expected = $ask('預排課會算進點名進度嗎？');
        $this->assertStringContainsString('不計入點名進度', $expected[0]['text']);
        $this->assertSame($expected, $ask('預排課 會算進點名進度嗎？'));
        $this->assertSame($expected, $ask('預排課會算進點名進度嗎　?'));
        $this->assertSame($expected, $ask("預排課會算進\n點名進度嗎"));
        $this->assertSame([], $ask('預排課 能不能寄放腳踏車'));
        $this->assertSame([], $ask('XYZ_404 預排課 會算進點名進度嗎？'));
        $this->assertSame([], $ask('AB_103 點名'));
        $this->assertSame([], $ask('颱風 什麼時候來？'));

        $keywords = $ask('預排 點名');
        $this->assertNotEmpty($keywords);
        $this->assertSame($keywords, $ask('點名　預排'));
        $this->assertStringContainsString('預排', $keywords[0]['title'].$keywords[0]['text']);
        $this->assertStringContainsString('點名', $keywords[0]['title'].$keywords[0]['text']);
    }

    public function test_search_help_follows_the_audience_rule_and_logs_declared_arguments_only(): void
    {
        $title = '結案欠款可確認不收'; // a director-only card
        $teacher = $this->tool($this->connect($this->allowedUser('T'))['access_token'], 'search_help', ['query' => $title]);
        $access = $this->connect($this->allowedUser('D'))['access_token'];
        $director = $this->tool($access, 'search_help', ['query' => $title]);

        $this->assertNotContains($title, array_column($teacher['results'], 'title'));
        $this->assertContains($title, array_column($director['results'], 'title'));

        $args = ['query' => $title, 'personal_note' => '0912345678'];
        $result = $this->postJson('/mcp', $this->rpc('search_help', $args), $this->bearer($access))->assertOk()->json('result');
        $this->assertTrue($result['isError']);
        $this->assertArrayNotHasKey('structuredContent', $result);
        $this->assertStringNotContainsString('0912345678', json_encode($result, JSON_THROW_ON_ERROR));
        $meta = json_decode(DB::table('security_audit_events')->where('event_type', 'mcp.call')->latest('id')->value('metadata'), true);
        $this->assertSame('query', $meta['arg_keys']); // the undeclared key is not stored
        $this->assertStringNotContainsString('personal_note', json_encode($meta, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('0912345678', json_encode($meta, JSON_THROW_ON_ERROR));
    }

    public function test_search_help_returns_staff_release_notes_and_logs_argument_names_only(): void
    {
        $access = $this->connect($this->allowedUser())['access_token'];
        $out = $this->tool($access, 'search_help', ['query' => '各科輪流排']);

        $this->assertNotEmpty($out['results']);
        $this->assertSame(['title', 'date', 'text'], array_keys($out['results'][0]));
        $row = DB::table('security_audit_events')->where('event_type', 'mcp.call')->latest('id')->first();
        $meta = json_decode($row->metadata, true);
        $this->assertSame('search_help', $meta['tool']);
        $this->assertSame('query', $meta['arg_keys']);
        $this->assertStringNotContainsString('各科輪流排', $row->metadata); // argument values are never logged
    }
}
