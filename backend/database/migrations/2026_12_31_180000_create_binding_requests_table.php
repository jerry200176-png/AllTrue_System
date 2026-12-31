<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PB-06 (#1442): a parent asks to be bound to a child; the campus approves. Holds a phone number, so rows are
 * deleted after 90 days (privacy:prune-logs). No foreign keys, like student_line_bindings.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('binding_requests')) {
            return;
        }
        Schema::create('binding_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('campus_id');
            $table->string('line_user_id', 64);
            $table->string('claimed_name', 32);
            $table->string('relationship', 10);
            $table->string('phone', 10)->nullable(); // cleared once the campus decides
            $table->unsignedBigInteger('sent_at_ms'); // when the parent sent it, by LINE's clock: a redelivery is not a new request
            $table->string('status', 10)->default('pending');
            $table->unsignedBigInteger('student_id')->nullable(); // set on approval
            $table->unsignedBigInteger('binding_id')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['campus_id', 'status'], 'binding_requests_campus_status_idx');
            $table->index(['line_user_id', 'campus_id'], 'binding_requests_line_campus_idx');
            $table->unique(['line_user_id', 'campus_id', 'claimed_name', 'sent_at_ms'], 'binding_requests_message_unique'); // two copies at once
            $table->index('student_id', 'binding_requests_student_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('binding_requests');
    }
};
