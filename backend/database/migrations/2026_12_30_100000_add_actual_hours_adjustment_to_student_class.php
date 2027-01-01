<?php

// ABOUTME: #6879 adds StudentClass.actual_hours_adjustment: the signed amount that brings an hourly count contract's
// ABOUTME: Charge from the stored whole-hour total to the hours of its own lessons. Nullable, no backfill, additive only.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('StudentClass', function (Blueprint $table): void {
            $table->integer('actual_hours_adjustment')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('StudentClass', function (Blueprint $table): void {
            $table->dropColumn('actual_hours_adjustment');
        });
    }
};
