<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #6468: what a director typed to the home-page assistant and how it ended, so unclear sentences can become rules.
 * Names are masked before a sentence is stored (AssistantSentenceText); privacy:prune-logs deletes it after a year.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('assistant_sentences')) {
            return;
        }
        Schema::create('assistant_sentences', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('campus_id');
            $table->unsignedBigInteger('created_by');
            $table->string('role', 32);
            $table->string('sentence', 200);
            $table->boolean('understood')->nullable(); // null = the timetable could not be read, so nobody knows
            $table->string('action', 32)->nullable(); // what it opened
            $table->string('outcome', 16)->nullable(); // confirmed | changed | cancelled | not_opened
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('outcome_at')->nullable();
            $table->index(['created_at', 'campus_id'], 'assistant_sentences_week_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_sentences');
    }
};
