<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #6440 step 1: one row per text a person sends to a campus LINE account, written once and never updated.
 * Binding commands (they carry a phone number or a one-time code) are never stored here.
 * Nothing writes to it until FEATURE_LINE_PARENT_MESSAGES_CAMPUS_{id} is on.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('line_parent_messages')) {
            return;
        }
        Schema::create('line_parent_messages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('campus_id');
            $table->string('event_id', 64); // LINE's webhookEventId: the same on a redelivery
            $table->string('line_user_id', 64);
            $table->json('student_ids'); // this campus's children at that moment; [] = not bound
            $table->text('body');
            $table->dateTime('sent_at'); // LINE's own time of the message
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['campus_id', 'event_id'], 'line_parent_messages_event_unique');
            $table->index(['campus_id', 'sent_at'], 'line_parent_messages_campus_sent_idx');
        });
    }

    public function down(): void
    {
        // Intentionally empty: a rollback must not delete what parents wrote.
    }
};
