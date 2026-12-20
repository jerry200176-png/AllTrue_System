<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #6468: what a director tells the planner about one student (fixed lesson, times that do not work).
 * One visible, deletable row per fact; removed rows are kept with removed_at so a wrong delete can be read back.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('scheduling_notes')) {
            return;
        }
        Schema::create('scheduling_notes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('campus_id');
            $table->unsignedBigInteger('student_id');
            $table->string('kind', 16); // fixed | unavailable
            $table->unsignedTinyInteger('weekday')->nullable(); // ISO 1-7, unavailable only
            $table->time('start_time')->nullable(); // null = the whole day
            $table->time('end_time')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->unsignedBigInteger('removed_by')->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->index(['student_id', 'removed_at'], 'scheduling_notes_student_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduling_notes');
    }
};
