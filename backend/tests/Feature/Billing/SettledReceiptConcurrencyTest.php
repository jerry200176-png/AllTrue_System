<?php

namespace Tests\Feature\Billing;

use App\Models\PaymentReport;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\CleansCommittedRows;
use Tests\TestCase;

/** Two independent InnoDB sessions. Only committed synthetic fixtures are visible to both. */
final class SettledReceiptConcurrencyTest extends TestCase
{
    use BuildsSettledReceipt;
    use CleansCommittedRows;
    use RefreshDatabase;

    protected $connectionsToTransact = [];

    private function cleanupRequest(array $ctx): void
    {
        $this->beforeApplicationDestroyed(static function () use ($ctx): void {
            DB::table('pop_execution_records')->where('operation_id', $ctx['operation_id'])->delete();
            DB::table('pop_operation_requests')->where('id', $ctx['operation_id'])->delete();
        });
    }

    private function contendDuringInvoiceChange(callable $contender, callable $operation): array
    {
        $primary = DB::getDefaultConnection();
        $name = 'settled_receipt_contender';
        config(['database.connections.'.$name => config('database.connections.'.$primary)]);
        DB::purge($name);
        $secondary = DB::connection($name);
        self::assertNotSame(DB::connection()->getPdo(), $secondary->getPdo());
        $secondary->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $guard = (object) ['armed' => true, 'blocked' => false];
        DB::listen(function ($query) use ($guard, $primary, $name, $contender): void {
            if (!$guard->armed || !str_starts_with($query->sql, 'update `Invoice`')) {
                return;
            }

            $guard->armed = false;
            DB::setDefaultConnection($name);
            try {
                $contender();
                self::fail('The competing operation did not wait for the invoice lock');
            } catch (QueryException $e) {
                self::assertSame(1205, (int) ($e->errorInfo[1] ?? 0));
                $guard->blocked = true;
            } finally {
                DB::setDefaultConnection($primary);
            }
        });
        try {
            $outcome = $operation();
            self::assertTrue($guard->blocked);
            return $outcome;
        } finally {
            $guard->armed = false;
            DB::setDefaultConnection($primary);
            DB::disconnect($name);
        }
    }

    public function test_same_request_and_competing_request_cannot_apply_or_restore_twice(): void
    {
        // Local migrations omit the generated slot flag that the production index uses.
        if (!\Illuminate\Support\Facades\Schema::hasColumn('ClassSession', 'ActiveSlotFlag')) {
            DB::statement("ALTER TABLE ClassSession ADD COLUMN ActiveSlotFlag TINYINT GENERATED ALWAYS AS (CASE WHEN Status = 'cancelled' THEN NULL ELSE 1 END) STORED");
            $this->beforeApplicationDestroyed(static fn () => DB::statement('ALTER TABLE ClassSession DROP COLUMN ActiveSlotFlag'));
        }
        ['service' => $service, 'context' => $ctx, 'p' => $p, 'plan' => $plan, 'evidence' => $evidence] = $this->settledExample();
        $this->cleanupRequest($ctx);
        $other = $this->requestFor($p);
        $this->cleanupRequest($other);
        $before = $evidence->capture($p, false);
        $result = $this->contendDuringInvoiceChange(
            fn () => $service->execute($plan, $other),
            fn () => $service->execute($plan, $ctx),
        );
        self::assertTrue($service->execute($plan, $ctx)['already_applied']);
        try {
            $service->execute($plan, $other);
            self::fail('A different request took over the correction');
        } catch (RuntimeException $e) {
            self::assertSame('settled_receipt_proof_or_state_mismatch', $e->getMessage());
        }
        self::assertSame(5000, (int) DB::table('Payment')->where('InvoiceID', $p['invoice_id'])->sum('Amount'));
        self::assertTrue($service->verify($plan, $result)['ok']);
        $undo = fn () => $service->rollback($result['snapshot'], $ctx);
        self::assertTrue($this->contendDuringInvoiceChange($undo, $undo)['ok']);
        self::assertTrue($undo()['already_rolled_back']);
        self::assertSame($before, $evidence->capture($p, false));
        self::assertSame(2, DB::table('pop_execution_records')->where('operation_id', $ctx['operation_id'])->count());
    }

    public function test_staff_void_waits_for_correction_and_later_changes_block_restore(): void
    {
        ['service' => $service, 'context' => $ctx, 'p' => $p, 'plan' => $plan] = $this->settledExample();
        $this->cleanupRequest($ctx);
        $this->withoutExceptionHandling();
        $headers = $this->staffHeaders();
        $void = fn (int $id) => $this->putJson('/api/v1/payment-reports/'.$id.'/void', ['void_reason' => 'Synthetic correction'], $headers);
        $result = $this->contendDuringInvoiceChange(
            fn () => $void($p['report_id']),
            fn () => $service->execute($plan, $ctx),
        );
        self::assertTrue($service->verify($plan, $result)['ok']);
        $replacement = PaymentReport::where('InvoiceID', $p['invoice_id'])->where('status', 'confirmed')->sole();
        $void($replacement->id)->assertOk();
        self::assertFalse($service->verify($plan, $result)['ok']);
        try {
            $service->rollback($result['snapshot'], $ctx);
            self::fail('Restore overwrote later work');
        } catch (RuntimeException $e) {
            self::assertSame('settled_receipt_proof_or_state_mismatch', $e->getMessage());
        }
        self::assertSame('voided', $replacement->fresh()->status);
        self::assertSame(0, (int) DB::table('Payment')->where('InvoiceID', $p['invoice_id'])->sum('Amount'));
    }

    public function test_staff_void_first_invalidates_the_old_preview(): void
    {
        ['service' => $service, 'context' => $ctx, 'p' => $p, 'plan' => $plan, 'evidence' => $evidence] = $this->settledExample();
        $this->cleanupRequest($ctx);
        $this->putJson('/api/v1/payment-reports/'.$p['report_id'].'/void', ['void_reason' => 'Earlier work'], $this->staffHeaders())->assertOk();
        $state = $evidence->capture($p, false);
        try {
            $service->execute($plan, $ctx);
            self::fail('The correction overwrote an earlier void');
        } catch (RuntimeException $e) {
            self::assertSame('settled_receipt_proof_or_state_mismatch', $e->getMessage());
        }
        self::assertSame($state, $evidence->capture($p, false));
        self::assertSame(0, DB::table('pop_execution_records')->where('operation_id', $ctx['operation_id'])->count());
    }
}
