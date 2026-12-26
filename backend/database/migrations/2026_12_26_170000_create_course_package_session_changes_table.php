<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** #6672. One entry for the whole pool. No backfill from historical aggregate totals. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('course_package_session_changes')) {
            return;
        }

        Schema::create('course_package_session_changes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('package_id');
            $table->unsignedBigInteger('campus_id');
            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('actor_id');
            $table->unsignedBigInteger('member_id')->nullable();
            $table->uuid('request_id')->nullable();
            $table->unsignedBigInteger('previous_revision');
            $table->string('kind', 12);
            foreach (['total_before', 'total_after', 'used_before', 'remaining_before', 'remaining_after'] as $count) {
                $table->unsignedInteger($count);
            }
            $table->dateTime('recorded_at');
            $table->unique(['package_id', 'request_id'], 'cpsc_operation');
            $table->index(['package_id', 'id'], 'cpsc_history');
        });
    }

    public function down(): void
    {
        // Rolling back the application must not discard a director's renewal history.
    }
};
