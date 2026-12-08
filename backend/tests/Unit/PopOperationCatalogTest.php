<?php

namespace Tests\Unit;

use App\Operations\PopOperationCatalog;
use App\Operations\PopOperationService;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ReflectionMethod;

final class PopOperationCatalogTest extends TestCase
{
    public function test_versions_follow_the_configured_catalog_and_policy_files(): void
    {
        $dir = sys_get_temp_dir() . '/pop-versions-' . bin2hex(random_bytes(6));
        mkdir($dir); mkdir($dir . '/policies');
        $catalog = new PopOperationCatalog($dir . '/catalog.yaml');
        try {
            foreach ([[7, 11], [8, 12]] as [$catalogVersion, $policyVersion]) {
                file_put_contents($dir . '/catalog.yaml', "version: $catalogVersion\n");
                file_put_contents($dir . '/policies/default.yaml', "version: $policyVersion\n");
                self::assertSame($catalogVersion, $catalog->version());
                self::assertSame($policyVersion, $catalog->policyVersion());
            }
        } finally {
            unlink($dir . '/catalog.yaml'); unlink($dir . '/policies/default.yaml');
            rmdir($dir . '/policies'); rmdir($dir);
        }
    }

    public function test_course_contract_repair_is_active_and_binds_to_pi_local_execution(): void
    {
        $entry = (new PopOperationCatalog(dirname(__DIR__, 3) . '/operations/catalog.yaml'))->operation('course-contract-repair');

        self::assertSame('active', $entry['lifecycle']);
        self::assertSame('pop-pi-local', $entry['execution_authority']);
        self::assertSame('founder-explicit-single-repair', $entry['approval_policy']);
        self::assertSame(['super_admin'], $entry['approver_roles']);
        self::assertTrue($entry['founder_approval_required']);
        self::assertContains('verify', $entry['capabilities']);
        self::assertContains('rollback', $entry['capabilities']);
    }

    public function test_muzha_schedule_repair_requires_exact_pop_policy_shape(): void
    {
        $catalog = new PopOperationCatalog(dirname(__DIR__, 3) . '/operations/catalog.yaml');
        $service = new PopOperationService($catalog);
        $method = new ReflectionMethod($service, 'approvalRoles');
        $entry = $catalog->operation('muzha-fixed-schedule-20261001');
        self::assertSame('active', $entry['lifecycle']);
        self::assertSame('pop-pi-local', $entry['execution_authority']);
        self::assertSame(['super_admin'], $method->invoke($service, $entry));
        self::assertSame(['campus_id', 'decision_reference'], $entry['parameter_keys']);
        // Retired (#3627): the entry stays for past records, the strategy can no longer plan or execute.
        self::assertSame(['operation_retired'], (new \App\Operations\Strategies\MuzhaFixedScheduleStrategy())->plan([])['errors']);
        $entry['blast_radius'] = 'branch_wide';
        $this->expectException(RuntimeException::class);
        $method->invoke($service, $entry);
    }

    public function test_unpaid_hidden_closures_requires_exact_pop_policy_shape(): void
    {
        $catalog = new PopOperationCatalog(dirname(__DIR__, 3) . '/operations/catalog.yaml');
        $service = new PopOperationService($catalog);
        $method = new ReflectionMethod($service, 'approvalRoles');
        $entry = $catalog->operation('unpaid-hidden-closures-20261005');
        self::assertSame('pop-pi-local', $entry['execution_authority']);
        self::assertSame(['decision_reference'], $entry['parameter_keys']);
        self::assertSame(['super_admin'], $method->invoke($service, $entry));
        $entry['blast_radius'] = 'branch_wide';
        $this->expectException(RuntimeException::class);
        $method->invoke($service, $entry);
    }

    public function test_td076_repairs_require_exact_pop_policy_shape_and_digest_parameter(): void
    {
        $catalog = new PopOperationCatalog(dirname(__DIR__, 3) . '/operations/catalog.yaml');
        $service = new PopOperationService($catalog);
        $method = new ReflectionMethod($service, 'approvalRoles');
        self::assertSame(['super_admin'], $method->invoke($service, $catalog->operation('td076-r2-history-pins-20261006')));
        $entry = $catalog->operation('td076-r1-collision-keepers-20261006');
        self::assertSame(['campus_id', 'decision_reference', 'expected_digest'], $entry['parameter_keys']);
        self::assertSame(['super_admin'], $method->invoke($service, $entry));
        $entry['parameter_keys'] = ['campus_id', 'decision_reference'];
        $this->expectException(RuntimeException::class);
        $method->invoke($service, $entry);
    }

    public function test_muzha_chen_billing_catchup_requires_exact_pop_policy_shape(): void
    {
        $catalog = new PopOperationCatalog(dirname(__DIR__, 3) . '/operations/catalog.yaml');
        $service = new PopOperationService($catalog);
        $method = new ReflectionMethod($service, 'approvalRoles');
        $entry = $catalog->operation('muzha-chen-billing-catchup-20261005');
        self::assertSame('pop-pi-local', $entry['execution_authority']);
        self::assertSame(['decision_reference'], $entry['parameter_keys']);
        self::assertSame(['super_admin'], $method->invoke($service, $entry));
        $entry['blast_radius'] = 'branch_wide';
        $this->expectException(RuntimeException::class);
        $method->invoke($service, $entry);
    }

    public function test_unbilled_backlog_catchup_requires_exact_pop_policy_shape(): void
    {
        $catalog = new PopOperationCatalog(dirname(__DIR__, 3) . '/operations/catalog.yaml');
        $service = new PopOperationService($catalog);
        $method = new ReflectionMethod($service, 'approvalRoles');
        $entry = $catalog->operation('unbilled-backlog-catchup-20261006');
        self::assertSame(['campus_ids', 'decision_reference', 'expected_digest'], $entry['parameter_keys']);
        self::assertSame(['super_admin'], $method->invoke($service, $entry));
        $entry['blast_radius'] = 'branch_wide';
        $this->expectException(RuntimeException::class);
        $method->invoke($service, $entry);
    }

    public function test_billing_period_rekey_requires_exact_pop_policy_shape(): void
    {
        $catalog = new PopOperationCatalog(dirname(__DIR__, 3) . '/operations/catalog.yaml');
        $service = new PopOperationService($catalog);
        $method = new ReflectionMethod($service, 'approvalRoles');
        $entry = $catalog->operation('billing-period-rekey-20261107');
        self::assertSame(['campus_ids', 'decision_reference', 'expected_digest'], $entry['parameter_keys']);
        self::assertSame(['super_admin'], $method->invoke($service, $entry));
        $entry['blast_radius'] = 'branch_wide';
        $this->expectException(RuntimeException::class);
        $method->invoke($service, $entry);
    }

    public function test_each_exact_billing_operation_accepts_only_its_own_blast_radius(): void
    {
        $catalog = new PopOperationCatalog(dirname(__DIR__, 3) . '/operations/catalog.yaml');
        $method = new ReflectionMethod(new PopOperationService($catalog), 'approvalRoles');
        $radius = ['unbilled-backlog-catchup-20261006' => 'new_contract_invoice_item_per_uncovered_contract_month', 'billing-period-rekey-20261107' => 'invoice_billing_period_and_note_tag_only'];
        foreach ($radius as $id => $own) {
            $entry = $catalog->operation($id);
            self::assertSame(['super_admin'], $method->invoke(new PopOperationService($catalog), $entry), "$id with its own radius");
            $entry['blast_radius'] = $radius[array_values(array_diff(array_keys($radius), [$id]))[0]];
            $refused = false;
            try { $method->invoke(new PopOperationService($catalog), $entry); } catch (RuntimeException) { $refused = true; }
            self::assertTrue($refused, "$id must refuse the other operation's radius");
        }
    }

    public function test_invoice1997_stale_values_requires_exact_pop_policy_shape(): void
    {
        $catalog = new PopOperationCatalog(dirname(__DIR__, 3) . '/operations/catalog.yaml');
        $service = new PopOperationService($catalog);
        $method = new ReflectionMethod($service, 'approvalRoles');
        $entry = $catalog->operation('invoice1997-stale-values-20261008');
        self::assertSame('pop-pi-local', $entry['execution_authority']);
        self::assertSame(['decision_reference'], $entry['parameter_keys']);
        self::assertSame(['super_admin'], $method->invoke($service, $entry));
        $entry['blast_radius'] = 'branch_wide';
        $this->expectException(RuntimeException::class);
        $method->invoke($service, $entry);
    }

    public function test_past_scheduled_cancel_requires_exact_pop_policy_shape(): void
    {
        $catalog = new PopOperationCatalog(dirname(__DIR__, 3) . '/operations/catalog.yaml');
        $service = new PopOperationService($catalog);
        $method = new ReflectionMethod($service, 'approvalRoles');
        $entry = $catalog->operation('cancel-past-scheduled-course2942-20261008');
        self::assertSame('pop-pi-local', $entry['execution_authority']);
        self::assertSame(['decision_reference'], $entry['parameter_keys']);
        self::assertSame(['super_admin'], $method->invoke($service, $entry));
        $entry['blast_radius'] = 'branch_wide';
        $this->expectException(RuntimeException::class);
        $method->invoke($service, $entry);
    }

    public function test_past_scheduled_cancel_3380_shares_strategy_and_policy_shape(): void
    {
        $catalog = new PopOperationCatalog(dirname(__DIR__, 3) . '/operations/catalog.yaml');
        $service = new PopOperationService($catalog);
        $entry = $catalog->operation('cancel-past-scheduled-course3380-20261118');
        self::assertSame(\App\Operations\Strategies\PastScheduledSessionsCancelStrategy::class, $entry['strategy_class']);
        self::assertSame(['decision_reference'], $entry['parameter_keys']);
        self::assertSame(['super_admin'], (new ReflectionMethod($service, 'approvalRoles'))->invoke($service, $entry));
    }

    public function test_package_ledger_net_repair_requires_founder_approval_and_exact_pop_policy_shape(): void
    {
        $catalog = new PopOperationCatalog(dirname(__DIR__, 3) . '/operations/catalog.yaml');
        $service = new PopOperationService($catalog);
        $roles = new ReflectionMethod($service, 'approvalRoles');
        $founder = new ReflectionMethod($service, 'assertFounderApprovalReference');
        $entry = $catalog->operation('package-ledger-net-repair-4455');
        self::assertSame([true, 'pop-pi-local', ['decision_reference']],
            [$entry['founder_approval_required'], $entry['execution_authority'], $entry['parameter_keys']]);
        self::assertSame(['super_admin'], $roles->invoke($service, $entry));
        $founder->invoke($service, $entry, 'founder-go-package-ledger-net-repair-4455');
        $thrown = false; // not self::fail() in the try: PHPUnit's own failure is a RuntimeException too
        try {
            $founder->invoke($service, $entry, 'director-approval-4455');
        } catch (RuntimeException) {
            $thrown = true;
        }
        self::assertTrue($thrown, 'a non founder-go reference must be rejected');
        $entry['founder_approval_required'] = false;
        $this->expectException(RuntimeException::class);
        $roles->invoke($service, $entry);
    }

    public function test_standing_a_auto_reference_is_accepted_only_for_the_reviewed_append_only_operations(): void
    {
        $path = dirname(__DIR__, 3) . '/operations/catalog.yaml';
        $catalog = new PopOperationCatalog($path);
        $service = new PopOperationService($catalog);
        $check = new ReflectionMethod($service, 'assertFounderApprovalReference');
        $d = 'abcdef012345';
        $check->invoke($service, $catalog->operation('td076-r2-history-pins-20261006'), "standing-a-auto-pop-td076-occurrence-repairs-$d");
        $refused = [
            ['td076-r1-collision-keepers-20261006', "standing-a-auto-pop-td076-occurrence-repairs-$d"],
            ['unbilled-backlog-catchup-20261006', "standing-a-auto-pop-unbilled-backlog-catchup-$d"],
            ['package-ledger-net-repair-4455', "standing-a-auto-pop-package-ledger-net-repair-4455-$d"],
            ['td076-r2-history-pins-20261006', "standing-a-auto-pop-package-ledger-net-repair-4455-$d"],
            ['td076-r2-history-pins-20261006', 'standing-a-auto-pop-td076-occurrence-repairs-ABCDEF012345'],
            ['td076-r2-history-pins-20261006', "standing-a-auto-pop-td076-occurrence-repairs-$d\n"],
            ['td076-r2-history-pins-20261006', "Standing-A-Auto-pop-td076-occurrence-repairs-$d"],
        ];
        preg_match_all('/^  ([a-z0-9-]+):\s*$/m', (string) file_get_contents($path), $ids);
        self::assertGreaterThan(10, count($ids[1]));
        foreach (array_diff($ids[1], ['td076-r2-history-pins-20261006']) as $id) {
            $refused[] = [$id, "standing-a-auto-pop-td076-occurrence-repairs-$d"]; // founder-scoped or not
        }
        foreach ($refused as [$id, $reference]) {
            $thrown = false; // not self::fail() in the try: PHPUnit's own failure is a RuntimeException too
            try {
                $check->invoke($service, $catalog->operation($id), $reference);
            } catch (RuntimeException) {
                $thrown = true;
            }
            self::assertTrue($thrown, "$id must refuse $reference");
        }
    }

    public function test_contract_charge_correction_requires_founder_approval_and_exact_pop_policy_shape(): void
    {
        $catalog = new PopOperationCatalog(dirname(__DIR__, 3) . '/operations/catalog.yaml');
        $service = new PopOperationService($catalog);
        $roles = new ReflectionMethod($service, 'approvalRoles');
        $founder = new ReflectionMethod($service, 'assertFounderApprovalReference');
        $entry = $catalog->operation('contract-charge-correction-3868');
        self::assertSame([true, 'pop-pi-local', ['decision_reference']],
            [$entry['founder_approval_required'], $entry['execution_authority'], $entry['parameter_keys']]);
        self::assertSame(['super_admin'], $roles->invoke($service, $entry));
        $founder->invoke($service, $entry, 'founder-go-contract-charge-correction-3868-repair');
        try {
            $founder->invoke($service, $entry, 'director-approval-3868');
            self::fail('a non founder-go reference must be rejected');
        } catch (RuntimeException) {
        }
        $entry['founder_approval_required'] = false;
        $this->expectException(RuntimeException::class);
        $roles->invoke($service, $entry);
    }

    public function test_backfilled_past_lessons_removal_requires_the_exact_founder_shape_and_co_commits(): void
    {
        $catalog = new PopOperationCatalog(dirname(__DIR__, 3) . '/operations/catalog.yaml');
        $service = new PopOperationService($catalog);
        $roles = new ReflectionMethod($service, 'approvalRoles');
        $entry = $catalog->operation('backfilled-past-lessons-removal-5803');
        self::assertSame([true, false, false, ['decision_reference', 'expected_digest']], [$entry['founder_approval_required'], $entry['reversible'], $entry['rollback_supported'], $entry['parameter_keys']]);
        self::assertSame(['super_admin'], $roles->invoke($service, $entry));
        self::assertTrue((new ReflectionMethod($service, 'dbOnlyExactRepair'))->invoke($service, $entry['strategy_class']));
        $entry['blast_radius'] = 'global';
        $this->expectException(RuntimeException::class);
        $roles->invoke($service, $entry);
    }

    public function test_unused_lessons_closeout_requires_founder_approval_and_exact_pop_policy_shape(): void
    {
        $catalog = new PopOperationCatalog(dirname(__DIR__, 3) . '/operations/catalog.yaml');
        $service = new PopOperationService($catalog);
        $roles = new ReflectionMethod($service, 'approvalRoles');
        $founder = new ReflectionMethod($service, 'assertFounderApprovalReference');
        $entry = $catalog->operation('unused-lessons-contract-closeout-5617');
        self::assertSame([true, 'pop-pi-local', ['decision_reference'], 'exact_manifest_one_course_lessons_count_charge_invoice'],
            [$entry['founder_approval_required'], $entry['execution_authority'], $entry['parameter_keys'], $entry['blast_radius']]);
        self::assertSame(['super_admin'], $roles->invoke($service, $entry));
        $founder->invoke($service, $entry, 'founder-go-unused-lessons-closeout-5617');
        try {
            $founder->invoke($service, $entry, 'director-approval-5617');
            self::fail('a non founder-go reference must be rejected');
        } catch (RuntimeException) {
        }
        $other = $entry;
        $other['blast_radius'] = 'exact_manifest_student_class_charge_only';
        try {
            $roles->invoke($service, $other);
            self::fail('another operation\'s blast radius must be rejected');
        } catch (RuntimeException) {
        }
        $entry['founder_approval_required'] = false;
        $this->expectException(RuntimeException::class);
        $roles->invoke($service, $entry);
    }

    public function test_lesson_reassign_48562_requires_founder_approval_and_exact_pop_policy_shape(): void
    {
        $catalog = new PopOperationCatalog(dirname(__DIR__, 3) . '/operations/catalog.yaml');
        $service = new PopOperationService($catalog);
        $roles = new ReflectionMethod($service, 'approvalRoles');
        $founder = new ReflectionMethod($service, 'assertFounderApprovalReference');
        $entry = $catalog->operation('lesson-reassign-48562-20261207');
        self::assertSame(
            [true, false, false, 'pop-pi-local', ['decision_reference'], 'exact_manifest_two_courses_lesson_reassign_schedule_align'],
            [$entry['founder_approval_required'], $entry['reversible'], $entry['rollback_supported'], $entry['execution_authority'], $entry['parameter_keys'], $entry['blast_radius']]
        );
        self::assertSame(['super_admin'], $roles->invoke($service, $entry));
        self::assertTrue((new ReflectionMethod($service, 'dbOnlyExactRepair'))->invoke($service, $entry['strategy_class']));
        $founder->invoke($service, $entry, 'founder-go-pop-lesson-reassign-48562');
        try {
            $founder->invoke($service, $entry, 'director-approval-48562');
            self::fail('a non founder-go reference must be rejected');
        } catch (RuntimeException) {
        }
        $badRadius = $entry;
        $badRadius['blast_radius'] = 'global';
        try {
            $roles->invoke($service, $badRadius);
            self::fail('another blast radius must be rejected');
        } catch (RuntimeException) {
        }
        $badReversible = $entry;
        $badReversible['reversible'] = true;
        try {
            $roles->invoke($service, $badReversible);
            self::fail('reversible=true must be rejected when no rollback adapter exists');
        } catch (RuntimeException) {
        }
        $entry['founder_approval_required'] = false;
        $this->expectException(RuntimeException::class);
        $roles->invoke($service, $entry);
    }

    public function test_founder_scoped_policy_is_supported_only_for_the_safe_course_repair_shape(): void
    {
        $catalog = new PopOperationCatalog(dirname(__DIR__, 3) . '/operations/catalog.yaml');
        $service = new PopOperationService($catalog);
        $method = new ReflectionMethod($service, 'approvalRoles');
        $method->setAccessible(true);

        self::assertSame(['super_admin'], $method->invoke($service, $catalog->operation('course-contract-repair')));
        self::assertSame(['director', 'super_admin'], $method->invoke($service, [
            'id' => 'other-operation',
            'approval_policy' => 'critical-dual-approval',
            'approver_roles' => ['director', 'super_admin'],
        ]));

        $invalid = $catalog->operation('course-contract-repair');
        $invalid['blast_radius'] = 'multi_row';
        $this->expectException(RuntimeException::class);
        $method->invoke($service, $invalid);
    }

    public function test_reviewed_monthly_shape_never_claims_cash_is_reversible(): void
    {
        $catalog = new PopOperationCatalog(dirname(__DIR__, 3) . '/operations/catalog.yaml');
        $service = new PopOperationService($catalog);
        $method = new ReflectionMethod($service, 'approvalRoles');
        $entry = $catalog->operation('reviewed-monthly-accounting-correction');
        self::assertSame(['super_admin'], $method->invoke($service, $entry));
        self::assertSame('planned', $catalog->operation('monthly-accounting-correction')['lifecycle']);
        $policy = json_decode(file_get_contents(dirname(__DIR__, 3) . '/' . $entry['eligibility_policy']), true);
        self::assertIsArray($policy['eligible_cases']);
        self::assertLessThanOrEqual(1, count($policy['eligible_cases']));
        $entry['reversible'] = true;
        $this->expectException(RuntimeException::class);
        $method->invoke($service, $entry);
    }

    public function test_founder_scoped_approval_reference_requires_explicit_founder_go_marker(): void
    {
        $catalog = new PopOperationCatalog(dirname(__DIR__, 3) . '/operations/catalog.yaml');
        $service = new PopOperationService($catalog);
        $method = new ReflectionMethod($service, 'assertFounderApprovalReference');
        $method->setAccessible(true);
        $entry = $catalog->operation('course-contract-repair');

        $this->expectException(RuntimeException::class);
        $method->invoke($service, $entry, 'director-approval-123');
    }

    public function test_package_reassign_2219_requires_exact_pop_policy_shape(): void
    {
        $catalog = new PopOperationCatalog(dirname(__DIR__, 3) . '/operations/catalog.yaml');
        $service = new PopOperationService($catalog);
        $method = new ReflectionMethod($service, 'approvalRoles');
        $entry = $catalog->operation('package-reassign-2219-20261207');
        self::assertSame('active', $entry['lifecycle']);
        self::assertSame('pop-pi-local', $entry['execution_authority']);
        self::assertSame(['decision_reference'], $entry['parameter_keys']);
        self::assertFalse($entry['reversible']);
        self::assertFalse($entry['rollback_supported']);
        self::assertSame(['super_admin'], $method->invoke($service, $entry));
        $entry['blast_radius'] = 'branch_wide';
        $this->expectException(RuntimeException::class);
        $method->invoke($service, $entry);
    }
}
