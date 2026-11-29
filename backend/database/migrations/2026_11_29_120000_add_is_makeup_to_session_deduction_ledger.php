<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #3984 item 2: an attendance deduct records whether its lesson was a makeup (`schedules.type='extra'`), so a
 * recount after the actual-duration gate turns off still knows which minute rows are #613 makeups even when the
 * extra schedules row is later deleted. NULL = written before this column (unknown): the recount falls back to
 * the schedules lookup, so no backfill is needed and no existing row changes meaning.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('session_deduction_ledger')) {
            return;
        }
        Schema::table('session_deduction_ledger', function (Blueprint $table) {
            if (!Schema::hasColumn('session_deduction_ledger', 'is_makeup')) {
                $table->boolean('is_makeup')->nullable()->after('minutes');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('session_deduction_ledger')) {
            return;
        }
        Schema::table('session_deduction_ledger', function (Blueprint $table) {
            if (Schema::hasColumn('session_deduction_ledger', 'is_makeup')) {
                $table->dropColumn('is_makeup');
            }
        });
    }
};
