<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive (#5776 PR-A): the campus a course is taught at when it differs from the student's (billing) campus.
 * NULL = the student's campus, so every existing row keeps today's behaviour; no default, no backfill.
 * The index serves the guard's per-campus teacher reads in PR-B.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('StudentClass', function (Blueprint $table) {
            $table->integer('teaching_campus_id')->nullable();
            $table->index(['teaching_campus_id', 'TeacherID'], 'sc_teaching_campus_teacher_idx');
        });
    }

    public function down(): void
    {
        Schema::table('StudentClass', function (Blueprint $table) {
            $table->dropIndex('sc_teaching_campus_teacher_idx');
            $table->dropColumn('teaching_campus_id');
        });
    }
};
