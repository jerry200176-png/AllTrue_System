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
        $this->store($this->rows([
            'package_over_debit' => ['count' => 3], 'stranded_prepaid_course' => ['count' => 7],
            'paid_flag_vs_invoice' => ['census_error' => 1], 'session_debited_twice' => ['truncated' => true],
        ]));

        $response = $this->health('A')->assertOk();
        $block = $response->json('nightly_checks');
        $this->assertSame(['status', 'produced_at', 'conditions'], array_keys($block));
        $this->assertSame('2036-07-10T04:00:30+08:00', $block['produced_at']);
        $counts = ['package_over_debit' => 3, 'stranded_prepaid_course' => 7, 'paid_flag_vs_invoice' => null, 'session_debited_twice' => null];
        $this->assertSame(array_map(static fn (string $key): array => [
            'key' => $key, 'count' => array_key_exists($key, $counts) ? $counts[$key] : 0,
            'enforced' => in_array($key, SchedulerEvidence::BUG_ENFORCED_CODES, true),
        ], SchedulerEvidence::BUG_CONDITION_CODES), $block['conditions']);
        $this->assertStringNotContainsString(self::PRIVATE_TEXT, $response->getContent());
        $this->assertStringNotContainsString('scheduler-output', $response->getContent());
    }

    public function test_a_condition_the_stored_run_did_not_have_is_listed_as_not_measured(): void
    {
        $this->store(array_values(array_filter($this->rows(), static fn (array $r): bool => $r['key'] !== 'package_over_debit')));
        $rows = array_column(NightlyBugCounts::latest()['conditions'], null, 'key');
        $this->assertCount(count(SchedulerEvidence::BUG_CONDITION_CODES), $rows);
        $this->assertSame(['key' => 'package_over_debit', 'count' => null, 'enforced' => true], $rows['package_over_debit']);
    }

    public function test_the_workflow_copy_of_the_registry_matches(): void
    {
        $copy = json_decode((string) file_get_contents(base_path('../scripts/nightly_bug_conditions.json')), true)['conditions'];
        $this->assertSame(SchedulerEvidence::BUG_CONDITION_CODES, array_keys($copy), 'add or remove the key in scripts/nightly_bug_conditions.json too');
        $this->assertSame(SchedulerEvidence::BUG_ENFORCED_CODES, array_keys(array_filter($copy)));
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
        $this->store($this->rows());
        $this->travelTo($this->ranAt->addDays(2));
        $this->assertSame('2036-07-10T04:00:30+08:00', NightlyBugCounts::latest()['produced_at']);
        $this->travelTo($this->ranAt->addDays(8));
        $this->assertSame(['status' => 'unavailable'], NightlyBugCounts::latest());
    }

    public function test_an_unreadable_newest_run_is_unavailable_even_when_an_older_one_is_good(): void
    {
        $this->store($this->rows());
        $next = $this->ranAt->addDay();
        $this->travelTo($next->setTime(22, 0));
        SchedulerEvidence::recordCompletion(self::JOB, 'failed', $next);
        $output = SchedulerEvidence::outputPath(self::JOB, $next);
        $json = static fn (array $rows, int $regressed = 0): string => (string) json_encode(['regressed' => $regressed, 'conditions' => $rows]);
        $all = $this->rows();
        $bad = [
            null, '', 'Illuminate\\Database\\QueryException', '7', $json([1]), $json([...$all, $all[0]]), $json($all, 1),
            $json($this->rows(['package_over_debit' => ['count' => -1]])), $json($this->rows(['package_over_debit' => ['count' => '0']])),
            $json($this->rows(['package_over_debit' => ['enforced' => false]])), $json($this->rows(['package_over_debit' => ['enforced' => 1]])),
            $json($this->rows(['stranded_prepaid_course' => ['enforced' => true]])), $json($this->rows(['package_over_debit' => ['census_error' => 2]])),
            $json($this->rows(['package_over_debit' => ['state' => self::PRIVATE_TEXT]])),
            $json([...$all, ['key' => 'unknown_lowercase_id'] + $all[0]]),
        ];
        foreach ($bad as $raw) {
            if ($raw !== null) {
                file_put_contents($output, $raw);
            }
            $this->assertSame(['status' => 'unavailable'], NightlyBugCounts::latest(), (string) $raw);
        }
        file_put_contents($output, $json($all));
        $this->assertSame('available', NightlyBugCounts::latest()['status']);
        file_put_contents(SchedulerEvidence::ledgerPath($next), "not json\n", FILE_APPEND);
        $this->assertSame(['status' => 'unavailable'], NightlyBugCounts::latest());
    }

    public function test_teachers_do_not_get_the_block(): void
    {
        $this->store($this->rows());
        $this->health('T')->assertOk()->assertJsonMissingPath('nightly_checks');
    }

    /** Every registered condition at zero, with overrides per key. @return list<array<string,mixed>> */
    private function rows(array $overrides = []): array
    {
        return array_map(static fn (string $key): array => ($overrides[$key] ?? []) + [
            'key' => $key, 'count' => 0, 'enforced' => in_array($key, SchedulerEvidence::BUG_ENFORCED_CODES, true),
            'state' => 'OPEN', 'label' => self::PRIVATE_TEXT, 'detail' => ['student_id' => self::PRIVATE_TEXT],
        ], SchedulerEvidence::BUG_CONDITION_CODES);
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
