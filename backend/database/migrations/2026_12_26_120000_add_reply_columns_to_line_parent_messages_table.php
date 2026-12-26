<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #6440 step 4: how a director finished with a parent's message. Four nullable columns, nothing filled in: every
 * existing row reads as "not handled yet". The reply lives in the parent's own row, so it goes with it after 90 days.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('line_parent_messages', 'handled_at')) {
            return;
        }
        Schema::table('line_parent_messages', function (Blueprint $table) {
            $table->dateTime('handled_at')->nullable();
            $table->unsignedBigInteger('handled_by')->nullable(); // the staff account that pressed the button
            $table->string('handled_as', 16)->nullable(); // closed list: App\Models\LineParentMessage
            $table->text('reply_body')->nullable(); // what was sent; null once erased
        });
    }

    public function down(): void
    {
        // Intentionally empty: a rollback must not delete what was answered.
    }
};
