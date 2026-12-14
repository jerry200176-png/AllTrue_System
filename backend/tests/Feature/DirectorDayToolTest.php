<?php

namespace Tests\Feature;

use App\Mcp\Servers\AllTrueServer;
use App\Mcp\Tools\AuditedTool;
use App\Models\AuthToken;
use App\Services\StaffReads\DirectorDay;
use Carbon\Carbon;
use Database\Factories\CampusFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsMcpClient;
use Tests\Concerns\BuildsTodayClassSessions;
use Tests\TestCase;

/** #6223. This fourth operation is NOT part of the current connector consent or product. */
final class DirectorDayToolTest extends TestCase
{
    use BuildsMcpClient;
    use BuildsTodayClassSessions;
    use RefreshDatabase;

    private const NAME = 'director_day';

    /** @return array{string, int} Connector access and the same synthetic staff member's ID. */
    private function client(string $type = 'D', array $branches = [1, 2]): array
    {
        config(['ai_mcp.enabled' => true, 'app.debug' => false]);
        foreach ([1 => '青山分校', 2 => '海岸分校'] as $id => $name) {
            if (!DB::table('Campus')->where('id', $id)->exists()) {
                CampusFactory::new()->create(['id' => $id, 'name' => $name]);
            }
        }

        $actor = $this->allowedUser($type, $branches);

        return [$this->connect($actor)['access_token'], (int) $actor->id];
    }

    private function discover(string $access): array
    {
        return $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
            $this->bearer($access))->assertOk()->json('result.tools');
    }

    private function callDay(string $access, array $params, int $expectedStatus = 200): array
    {
        return $this->postJson('/mcp', $this->rpc(self::NAME, $params), $this->bearer($access))->assertStatus($expectedStatus)->json();
    }

    private function checkDay(string $access, int $branch): array
    {
        $call = $this->callDay($access, ['branch_id' => $branch]);
        $this->assertArrayHasKey('result', $call);
        $result = $call['result'];
        $this->assertFalse($result['isError']);
        $this->assertSame($result['structuredContent'], json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR));

        return $result['structuredContent'];
    }

    private function assertUnavailable(array $reply): void
    {
        $this->assertTrue(isset($reply['error']['code']) || ($reply['result']['isError'] ?? false) === true);
        $this->assertArrayNotHasKey('structuredContent', $reply['result'] ?? []);
        $this->assertStringNotContainsString('今日測試', json_encode($reply, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public function test_current_product_and_teacher_cannot_list_or_call_the_candidate(): void
    {
        [$access] = $this->client();
        $this->assertSame(['whoami', 'search_help', 'my_reports'], array_column($this->discover($access), 'name'));
        $this->assertSame(-32602, $this->callDay($access, ['branch_id' => 1], 400)['error']['code']);
        $this->app->bind(AllTrueServer::class, DirectorDayTestServer::class);
        [$teacher] = $this->client('T');
        $this->assertNotContains(self::NAME, array_column($this->discover($teacher), 'name'));
        $this->assertSame(-32602, $this->callDay($teacher, ['branch_id' => 1], 400)['error']['code']);
    }

    public function test_ask_which_campus_then_check_today_and_repeat_without_creating_a_lesson(): void
    {
        $this->app->bind(AllTrueServer::class, DirectorDayTestServer::class);
        [$access, $actorId] = $this->client();
        $webSession = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $actorId, 'token' => $webSession, 'expires_at' => now()->addHour()]);
        $this->assertSame($actorId, (int) AuthToken::query()->where('token', $access)->sole()->user_id);
        $identity = $this->tool($access, 'whoami');
        $this->assertSame('director', $identity['role']);
        $this->assertSame([1, 2], array_column($identity['campuses'], 'id'));
        $catalog = array_column($this->discover($access), null, 'name');
        $this->assertArrayHasKey(self::NAME, $catalog);
        $tool = $catalog[self::NAME];
        $this->assertTrue($tool['annotations']['readOnlyHint']);
        $this->assertSame(['branch_id'], $tool['inputSchema']['required']);
        foreach ([[], ['branch_id' => '1'], ['branch_id' => true], ['branch_id' => 0]] as $args) {
            $this->assertUnavailable($this->callDay($access, $args));
        }
        // Includes a future class, approved leave and an absence. Settled is not the number present.
        $booked = $this->course->replicate()->forceFill(['ScheduleMode' => 'date', 'time' => '08:00']);
        $booked->save();
        foreach ([8 => 'scheduled', 9 => 'completed', 12 => 'leave', 13 => 'absent', 14 => 'scheduled',
            15 => 'leave_requested', 16 => 'rescheduled', 17 => 'suspended', 18 => 'cancelled'] as $hour => $status) {
            $this->lesson($status, ['StudentClassID' => $booked->ID,
                'StartTime' => sprintf('%02d:00:00', $hour), 'EndTime' => sprintf('%02d:00:00', $hour + 1)]);
        }
        $before = $this->state();
        $web = $this->withToken($webSession)->getJson('/api/v1/director/today-sessions?branch_id=1')->assertOk()->json();
        $this->assertSame(['scheduled', 'completed', 'projected', 'leave', 'absent', 'scheduled',
            'leave_requested', 'rescheduled', 'suspended'], array_column($web['data'], 'status'));
        $day = $this->checkDay($access, 1);
        $this->assertSame([
            'branch_id' => $web['branch_id'], 'date' => $web['date'], 'roll_call_total' => 5, 'pending' => 2, 'settled' => 3,
            'projected' => 1, 'leave_requested' => 1, 'rescheduled' => 1, 'suspended' => 1, 'ended_unmarked' => 1,
        ], $day);
        $validator = new \JsonSchema\Validator();
        $output = (object) $day;
        $validator->validate($output, json_decode(json_encode($tool['outputSchema'], JSON_THROW_ON_ERROR)));
        $this->assertTrue($validator->isValid(), json_encode($validator->getErrors()));
        $this->assertSame($day, $this->checkDay($access, 1));
        $otherWeb = $this->withToken($webSession)->getJson('/api/v1/director/today-sessions?branch_id=2')->assertOk()->json();
        $this->assertSame([], $otherWeb['data']);
        $other = $this->checkDay($access, 2);
        $this->assertSame([$otherWeb['branch_id'], $otherWeb['date']], [$other['branch_id'], $other['date']]);
        $this->assertSame(['branch_id' => 2, 'date' => self::DAY, 'roll_call_total' => 0, 'pending' => 0, 'settled' => 0,
            'projected' => 0, 'leave_requested' => 0, 'rescheduled' => 0, 'suspended' => 0, 'ended_unmarked' => 0], $other);
        $this->assertSame($before, $this->state());
        $events = DB::table('security_audit_events')->where('event_type', 'mcp.call')->where('outcome', 'success')
            ->where('metadata', 'like', '%director_day%')->pluck('metadata');
        $this->assertCount(3, $events);
        $meta = json_decode($events->first(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('branch_id', $meta['arg_keys']);
        $this->assertArrayNotHasKey('branch_id', $meta);
        $this->assertArrayNotHasKey('pending', $meta);
    }

    public function test_an_ended_lesson_without_a_live_sign_in_is_pending_exactly_once_even_if_the_course_looks_finished(): void
    {
        Carbon::setTestNow(Carbon::parse(self::DAY . ' 08:59:59', 'Asia/Taipei'));
        $this->app->bind(AllTrueServer::class, DirectorDayTestServer::class);
        [$access, $actorId] = $this->client();
        $session = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $actorId, 'token' => $session, 'expires_at' => now()->addHour()]);
        $ids = [];
        foreach ([5 => 'scheduled', 6 => 'completed', 7 => 'absent', 8 => 'attended'] as $hour => $status) {
            $ids[] = $this->lesson($status, ['StartTime' => sprintf('%02d:00:00', $hour), 'EndTime' => '09:00:00']);
        }
        $this->lesson('leave', ['StartTime' => '04:00:00', 'EndTime' => '05:00:00']);
        $this->lesson('scheduled');
        $active = \App\Models\StudentSignIn::create([
            'StudentClassID' => $this->course->ID, 'StudentID' => $this->course->StudentID, 'TeacherID' => $this->teacherId,
            'SignInDT' => self::DAY . ' 08:00:00', 'MDT' => now(), 'ClassSessionID' => $ids[3], 'Status' => 'present',
            'CampusID' => 1, 'SessionDeducted' => false,
        ]);
        $verify = function (array $expected, int $pending) use ($access, $session) {
            $before = $this->state();
            $web = $this->withToken($session)->getJson('/api/v1/director/today-sessions?branch_id=1')->assertOk()->json('data');
            $this->assertSame(['leave', 'scheduled', 'completed', 'absent', 'attended', 'scheduled'], array_column($web, 'status'));
            $actual = $this->checkDay($access, 1);
            $this->assertSame($pending, $actual['pending']);
            $this->assertSame(6 - $pending, $actual['settled']);
            $this->assertSame(6, $actual['roll_call_total']);
            $this->assertSame(count($expected), $actual['ended_unmarked']);
            $this->assertSame($expected, collect($web)->whereStrict('ended_unmarked', true)->pluck('id')->all());
            $this->assertEqualsCanonicalizing($expected, \App\Models\ClassSession::query()
                ->where('SessionDate', self::DAY)->endedUnmarked(now()->format('Y-m-d H:i:s'))->pluck('id')->all());
            $this->assertSame($before, $this->state());
        };
        $verify([], 2);
        Carbon::setTestNow(now()->addSecond());
        $verify(array_slice($ids, 0, 3), 4);
        $active->forceFill(['VoidedAt' => now()])->save();
        $verify($ids, 5);
        $this->assertSame(0, $this->checkDay($access, 2)['ended_unmarked']);
    }

    public function test_only_the_teaching_campus_counts_and_the_source_must_be_complete(): void
    {
        $this->app->bind(AllTrueServer::class, DirectorDayTestServer::class);
        [$access] = $this->client('D', [1]);
        $this->course->forceFill(['teaching_campus_id' => 2])->save();
        $this->assertUnavailable($this->callDay($access, ['branch_id' => 2]));
        $this->assertSame(0, $this->checkDay($access, 1)['projected']);
        [$hq] = $this->client('S', []);
        $this->assertUnavailable($this->callDay($hq, ['branch_id' => 999999]));
        $preview = $this->checkDay($hq, 2);
        $this->assertSame(1, $preview['projected']);
        $this->assertSame(0, $preview['roll_call_total']);
        $lesson = $this->lesson('unmapped');
        $before = $this->state();
        $this->assertUnavailable($this->callDay($hq, ['branch_id' => 2]));
        $this->assertSame($before, $this->state());

        DB::table('ClassSession')->where('id', $lesson)->update(['Status' => 'scheduled']);
        $fresh = $this->checkDay($hq, 2);
        $this->assertSame(1, $fresh['pending']);
        $this->assertSame(0, $fresh['projected']);
    }

    public function test_the_read_itself_requires_a_director_and_a_visible_campus(): void
    {
        $read = app(DirectorDay::class);
        foreach ([['teacher', [1]], ['director', []], ['director', [2]], ['pending', [1]]] as [$role, $campuses]) {
            $actor = \Illuminate\Http\Request::create('/');
            $actor->attributes->set('auth_role', $role);
            $actor->attributes->set('auth_campus_ids', $campuses);
            try {
                $read->read($actor, ['branch_id' => 1]);
                $this->fail('A hidden tool is not a substitute for checking the underlying read');
            } catch (\UnexpectedValueException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_every_supported_status_has_the_same_weight_as_in_the_director_dashboard(): void
    {
        $statuses = ['scheduled', 'attended', 'completed', 'projected', 'rescheduled', 'leave_requested', 'leave',
            'leave_adjusted', 'excused', 'absent', 'late', 'suspended', 'trial', 'trial_absent', 'tutoring_attend', 'tutoring_absent', 'duty'];
        $rows = [];
        foreach ($statuses as $index => $status) {
            $rows[] = ['student_class_id' => $index + 1, 'id' => $status === 'projected' ? null : $index + 1,
                'status' => $status, 'ended_unmarked' => false, 'start_time' => '10:00', 'end_time' => '11:00'];
        }
        $day = DirectorDay::summarize(['api_kind' => 'director_today', 'branch_id' => 1, 'date' => self::DAY,
            'completeness' => 'full', 'data' => $rows], 1);
        $this->assertSame(['branch_id' => 1, 'date' => self::DAY, 'roll_call_total' => 13, 'pending' => 1, 'settled' => 12,
            'projected' => 1, 'leave_requested' => 1, 'rescheduled' => 1, 'suspended' => 1, 'ended_unmarked' => 0], $day);
    }

    public function test_summary_rejects_partial_stale_wrong_campus_duplicate_and_invalid_rows(): void
    {
        $row = ['student_class_id' => 1, 'id' => 2, 'status' => 'scheduled', 'ended_unmarked' => false, 'start_time' => '10:00', 'end_time' => '11:00'];
        $preview = ['id' => null, 'status' => 'projected'] + $row;
        $valid = ['api_kind' => 'director_today', 'branch_id' => 1, 'date' => self::DAY, 'completeness' => 'full', 'data' => [$row]];
        $this->assertSame(1, DirectorDay::summarize($valid, 1)['pending']);
        foreach ([['api_kind' => 'other'], ['completeness' => 'partial'], ['branch_id' => 2], ['data' => null],
            ['data' => [$row, $row]], ['data' => [$preview, $preview]], ['data' => [['status' => 'future'] + $row]],
            ['data' => [array_diff_key($row, ['ended_unmarked' => true])]],
            ['data' => [['ended_unmarked' => 1] + $row]], ['data' => [['ended_unmarked' => true] + $preview]],
            ['data' => [['ended_unmarked' => true, 'status' => 'leave'] + $row]],
            ['data' => [['start_time' => '25:90'] + $row]], ['data' => [['id' => null] + $row]],
            ['data' => [['id' => 4] + $preview]], ['data' => [['student_class_id' => 0] + $row]]] as $bad) {
            try {
                DirectorDay::summarize($bad + $valid, 1);
                $this->fail('Unverified day was counted');
            } catch (\UnexpectedValueException) {
                $this->addToAssertionCount(1);
            }
        }
        Carbon::setTestNow(Carbon::parse(self::DAY . ' 16:01:00', 'UTC'));
        $this->expectException(\UnexpectedValueException::class);
        DirectorDay::summarize($valid, 1);
    }
}

/** Discovery in the test container only. Direct reads still enforce the dashboard's scope. */
final class DirectorDayTestServer extends AllTrueServer
{
    protected function boot(): void
    {
        parent::boot();
        if (in_array(request()->attributes->get('auth_role'), ['director', 'super_admin'], true)) {
            $this->tools[] = new AuditedTool('director_day', app(DirectorDay::class), '今日點名摘要',
                '查台北今天授課分校的點名與預排，先用 whoami 確認單一分校。待點名含尚未開課及已結束待補登，不能相加。已處理含請假和缺席。');
        }
    }
}
