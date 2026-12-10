<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive: when a person made this attendance mark. One nullable column, no default, no index, no backfill.
 * Set once on insert and never changed (MDT moves on every later edit), so the teacher's own-undo window
 * cannot be reopened by touching the row. Old rows stay NULL and are simply not teacher-undoable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('StudentSingIn', function (Blueprint $table) {
            $table->dateTime('RecordedAt')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('StudentSingIn', function (Blueprint $table) {
            $table->dropColumn('RecordedAt');
        });
    }
};
