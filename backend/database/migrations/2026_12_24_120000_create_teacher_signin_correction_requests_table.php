<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #6558: a teacher asks for a correction on their own punch; a director approves or rejects it.
 * A request never changes TeacherSingIn. An approved one points at the audit row that did (adjustment_id).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('teacher_signin_correction_requests')) {
            return;
        }
        Schema::create('teacher_signin_correction_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('teacher_signin_id');
            $table->unsignedBigInteger('teacher_id');
            $table->unsignedBigInteger('campus_id');
            // The punch as it was when the teacher asked: lets approval notice that it changed in between.
            $table->dateTime('original_signin_dt');
            $table->dateTime('original_signout_dt')->nullable();
            $table->dateTime('requested_signin_dt');
            $table->dateTime('requested_signout_dt')->nullable(); // null = still at work, sign-out not asked about
            $table->string('reason', 500);
            $table->string('status', 16)->default('pending'); // pending | approved | rejected
            $table->unsignedBigInteger('decided_by_user_id')->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->unsignedBigInteger('adjustment_id')->nullable();
            $table->timestamps();
            $table->index('teacher_signin_id', 'tscr_signin_idx');
            $table->index(['campus_id', 'status'], 'tscr_campus_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teacher_signin_correction_requests');
    }
};
