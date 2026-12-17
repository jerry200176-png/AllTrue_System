<?php

namespace Tests\Unit;

use App\Operations\PopOperationCatalog;
use App\Operations\PopOperationService;
use App\Operations\Strategies;
use Tests\TestCase;

/** #5739: which strategies run() switches to READ COMMITTED (the predicate is keyed on the strategy class). */
class PopReadCommittedSetTest extends TestCase
{
    public function test_switched_set_is_the_co_committing_repairs_with_plain_re_checks(): void
    {
        $service = new PopOperationService(new PopOperationCatalog(dirname(__DIR__, 3) . '/operations/catalog.yaml'));
        $reads = fn (string $class): bool => (new \ReflectionMethod(PopOperationService::class, 'readsCommitted'))->invoke($service, $class);

        foreach ([
            Strategies\UnpaidInvoiceChargeAlignmentStrategy::class, Strategies\PaidInvoiceChargeAlignmentStrategy::class,
            Strategies\PaymentReversalRestatementStrategy::class, Strategies\PaymentReportPendingReturnStrategy::class,
            Strategies\SettledReceiptCorrectionStrategy::class,
            Strategies\InvoiceHeaderItemRepairStrategy::class, Strategies\LegacyVoidLinkStrategy::class,
            Strategies\CourseContractChainRebalanceStrategy::class, Strategies\InappReportFollowupCommentStrategy::class,
            // and the DB-only exact repairs switched since #5735
            Strategies\UnpaidHiddenClosuresStrategy::class, Strategies\PackageLedgerNetRepairStrategy::class,
        ] as $class) {
            $this->assertTrue($reads($class), $class);
        }
        foreach ([
            Strategies\HistoricalOrphanInvoiceCloseoutStrategy::class, Strategies\SettledPackageRetirementStrategy::class,
            Strategies\BillingPeriodRekeyStrategy::class,
        ] as $class) {
            $this->assertFalse($reads($class), $class);
        }
    }
}
