<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\User;
use App\Models\UserCampus;
use App\Support\NightlyBugCounts;
use App\Support\SchedulerEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/** #6591: `health/detailed` repeats the last stored nightly result, totals only, and never runs the census itself. */
class NightlyBugCountsHealthTest extends TestCase
{
    use RefreshDatabase;

    private const JOB = 'bugs-verify-reproductions';
    private const PRIVATE_TEXT = 'SYNTHETIC_PRIVATE_TEXT_MUST_NOT_APPEAR';

    private CarbonImmutable $ranAt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ranAt = CarbonImmutable::parse('2036-07-10 04:00:30', SchedulerEvidence::TIMEZONE);
        $this->cleanArtifacts();
        SchedulerEvidence::ensureDirectories();
        $this->travelTo($this->ranAt->setTime(22, 0));
    }

    protected function tearDown(): void
    {
        $this->cleanArtifacts();
        parent::tearDown();
    }

    public function test_stored_result_is_reported_with_exactly_key_count_enforced_and_time(): void
    {
        $this->store([
            $this->row('fixed_bug', 3, true),
            $this->row('open_bug', 7, false),
            $this->row('crashed_census', 0, true) + ['census_error' => 1],
        ]);

        $response = $this->health('A')->assertOk();
        $this->assertSame([
            'status' => 'available',
            'produced_at' => '2036-07-10T04:00:30+08:00',
            'conditions' => [
                ['key' => 'fixed_bug', 'count' => 3, 'enforced' => true],
                ['key' => 'open_bug', 'count' => 7, 'enforced' => false],
                ['key' => 'crashed_census', 'count' => null, 'enforced' => true],
            ],
        ], $response->json('nightly_checks'));
        $this->assertStringNotContainsString(self::PRIVATE_TEXT, $response->getContent());
        $this->assertStringNotContainsString('scheduler-output', $response->getContent());
    }

    public function test_the_real_command_output_is_readable_with_every_condition(): void
    {
        Artisan::call('bugs:verify-reproductions', ['--json' => true]);
        file_put_contents(SchedulerEvidence::outputPath(self::JOB, $this->ranAt), Artisan::output());
        SchedulerEvidence::recordCompletion(self::JOB, 'success', $this->ranAt);

        $block = $this->health('A')->assertOk()->json('nightly_checks');
        $this->assertSame('available', $block['status']);
        $this->assertSame(SchedulerEvidence::BUG_CONDITION_CODES, array_column($block['conditions'], 'key'));
        $this->assertContains(true, array_column($block['conditions'], 'enforced'));
    }

    public function test_missing_result_is_explicitly_unavailable(): void
    {
        $this->assertSame(['status' => 'unavailable'], $this->health('A')->assertOk()->json('nightly_checks'));
    }

    public function test_an_older_run_keeps_its_own_time_so_the_reader_can_see_it_is_stale(): void
    {
        $this->store([$this->row('fixed_bug', 0, true)]);
        $this->travelTo($this->ranAt->addDays(2));
        $this->assertSame('2036-07-10T04:00:30+08:00', NightlyBugCounts::latest()['produced_at']);
        $this->travelTo($this->ranAt->addDays(8));
        $this->assertSame(['status' => 'unavailable'], NightlyBugCounts::latest());
    }

    public function test_an_unreadable_newest_run_is_unavailable_even_when_an_older_one_is_good(): void
    {
        $this->store([$this->row('fixed_bug', 0, true)]);
        $next = $this->ranAt->addDay();
        $this->travelTo($next->setTime(22, 0));
        SchedulerEvidence::recordCompletion(self::JOB, 'failed', $next);
        $output = SchedulerEvidence::outputPath(self::JOB, $next);
        $good = $this->row('fixed_bug', 0, true);
        $bad = [
            null, '', 'Illuminate\\Database\\QueryException', '7', '{"conditions":[]}', '{"conditions":[1]}',
            json_encode(['conditions' => [$good, $good]]),
            json_encode(['conditions' => [['count' => -1] + $good]]),
            json_encode(['conditions' => [['count' => '0'] + $good]]),
            json_encode(['conditions' => [['enforced' => 1] + $good]]),
            json_encode(['conditions' => [['key' => self::PRIVATE_TEXT] + $good]]),
        ];
        foreach ($bad as $raw) {
            if ($raw !== null) {
                file_put_contents($output, $raw);
            }
            $this->assertSame(['status' => 'unavailable'], NightlyBugCounts::latest(), (string) $raw);
        }
        file_put_contents($output, json_encode(['conditions' => [$good]]));
        $this->assertSame('available', NightlyBugCounts::latest()['status']);
        file_put_contents(SchedulerEvidence::ledgerPath($next), "not json\n", FILE_APPEND);
        $this->assertSame(['status' => 'unavailable'], NightlyBugCounts::latest());
    }

    public function test_teachers_do_not_get_the_block(): void
    {
        $this->store([$this->row('fixed_bug', 3, true)]);
        $this->health('T')->assertOk()->assertJsonMissingPath('nightly_checks');
    }

    /** @return array<string,mixed> */
    private function row(string $key, int $count, bool $enforced): array
    {
        return ['key' => $key, 'count' => $count, 'enforced' => $enforced, 'state' => 'OPEN', 'label' => self::PRIVATE_TEXT,
            'detail' => ['student_id' => self::PRIVATE_TEXT]];
    }

    private function store(array $rows): void
    {
        file_put_contents(SchedulerEvidence::outputPath(self::JOB, $this->ranAt), json_encode(['regressed' => 0, 'conditions' => $rows]));
        SchedulerEvidence::recordCompletion(self::JOB, 'success', $this->ranAt);
    }

    private function health(string $type): \Illuminate\Testing\TestResponse
    {
        $user = User::create(['LoginName' => "nightly-{$type}@example.com", 'Name' => 'Nightly', 'PSW' => 'x', 'type' => $type, 'MustChangePassword' => false]);
        UserCampus::create(['CampusID' => Campus::factory()->create()->id, 'UserID' => $user->id, 'Admin' => $type === 'A' ? 1 : 0, 'Approved' => 1]);
        $token = bin2hex(random_bytes(32));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return $this->withToken($token)->getJson('/api/v1/health/detailed');
    }

    private function cleanArtifacts(): void
    {
        foreach ([$this->ranAt, $this->ranAt->addDay()] as $day) {
            @unlink(SchedulerEvidence::ledgerPath($day));
            @unlink(SchedulerEvidence::outputPath(self::JOB, $day));
        }
    }
}
