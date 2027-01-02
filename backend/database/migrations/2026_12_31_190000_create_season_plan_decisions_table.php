<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 寒假加課: what the director decided about a suggestion and what the parent answered. One row per season, student and course.
 * New table only. No foreign keys, like binding_requests. Rollback: down() drops the table; no other table refers to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('season_plan_decisions')) {
            return;
        }
        Schema::create('season_plan_decisions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('campus_id');
            $table->string('season_key', 32);
            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('student_class_id');
            $table->string('decision', 10)->nullable(); // approved, skipped; null = undone
            $table->string('parent_answer', 5)->nullable(); // yes, no
            $table->json('slots')->nullable(); // the dates at approval, so the dates the parent was told do not move
            $table->unsignedBigInteger('decided_by');
            $table->timestamps();
            $table->unique(['campus_id', 'season_key', 'student_id', 'student_class_id'], 'season_plan_decisions_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('season_plan_decisions');
    }
};
