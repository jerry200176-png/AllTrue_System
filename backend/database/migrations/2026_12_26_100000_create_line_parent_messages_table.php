<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #6440 step 1: one row per text a person sends to a campus LINE account, numbers and e-mail masked, deleted after
 * 90 days by privacy:prune-logs. A message taken back in LINE, or of a deleted student, keeps only its id. Binding commands are never stored here.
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
            $table->string('message_id', 64); // LINE's message id: the same on a redelivery and in an unsend event
            $table->string('line_user_id', 64)->nullable(); // null when the sender is not bound; this and the next two are null once erased
            $table->json('student_ids')->nullable(); // this campus's children at that moment; [] = not bound
            $table->text('body')->nullable();
            $table->dateTime('sent_at'); // LINE's own time of the message
            $table->dateTime('erased_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['campus_id', 'message_id'], 'line_parent_messages_message_unique');
            $table->index(['campus_id', 'sent_at'], 'line_parent_messages_campus_sent_idx');
            $table->index('sent_at', 'line_parent_messages_sent_idx'); // the nightly delete
        });
    }

    public function down(): void
    {
        // Intentionally empty: a rollback must not delete what parents wrote.
    }
};
