<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #6468: the shape of each sentence typed to the home-page assistant and how it ended, for counts and to see which kinds
 * need a rule. No sentence, no name, no account: only closed values. privacy:prune-logs deletes a row after 180 days.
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
            $table->string('role', 32);
            $table->string('intent', 16); // closed lists: App\Models\AssistantSentence
            $table->boolean('has_student')->nullable(); // null = nobody looked at the timetable
            $table->string('date_kind', 8);
            $table->boolean('has_time');
            $table->boolean('has_teacher');
            $table->boolean('has_subject');
            $table->boolean('understood')->nullable(); // null = the timetable could not be read, so nobody knows
            $table->string('action', 16)->nullable(); // what it opened
            $table->string('outcome', 16)->nullable();
            $table->date('created_on'); // the day only
            $table->index(['created_on', 'campus_id'], 'assistant_sentences_week_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_sentences');
    }
};
