<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #6225 v1: parents/students report 段考 scores into the same exam_scores row.
 * `source` says who wrote the stored value; a different value from another source is parked in pending_* with
 * needs_check instead of overwriting.
 * Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exam_scores', function (Blueprint $table) {
            $table->string('source', 16)->default('teacher');
            $table->unsignedBigInteger('reported_by_parent_session_id')->nullable();
            $table->boolean('needs_check')->default(false);
            $table->decimal('pending_score', 8, 2)->nullable();
            $table->boolean('pending_is_absent')->nullable();
            $table->string('pending_source', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('exam_scores', function (Blueprint $table) {
            $table->dropColumn(['source', 'reported_by_parent_session_id', 'needs_check', 'pending_score', 'pending_is_absent', 'pending_source']);
        });
    }
};
