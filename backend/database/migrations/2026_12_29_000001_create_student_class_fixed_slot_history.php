<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('student_class_fixed_slot_history')) {
            Schema::create('student_class_fixed_slot_history', function (Blueprint $table) {
                $table->unsignedBigInteger('student_class_id')->primary();
                $table->json('periods');
                $table->foreign('student_class_id')->references('ID')->on('StudentClass')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        // A code rollback must preserve the dates already recorded by staff edits.
    }
};
