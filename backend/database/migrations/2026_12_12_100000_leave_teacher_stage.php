<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #6224 v1: teacher stage on the student_leave workflow + delivery log. Additive only
 * (nullable columns, no defaults, so existing rows are untouched).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('exception_workflows', 'teacher_user_id')) {
            Schema::table('exception_workflows', function (Blueprint $table) {
                $table->unsignedInteger('teacher_user_id')->nullable();
                $table->dateTime('teacher_confirmed_at')->nullable();
                $table->dateTime('offered_at')->nullable();
                $table->unsignedSmallInteger('failed_picks')->nullable();
                $table->dateTime('escalated_at')->nullable();
                $table->string('escalation_reason', 32)->nullable();
                $table->index(['status', 'teacher_user_id'], 'ew_status_teacher_idx');
            });
        }

        if (!Schema::hasTable('notification_deliveries')) {
            Schema::create('notification_deliveries', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('workflow_id');
                $table->string('recipient_type', 16);
                $table->unsignedBigInteger('recipient_id');
                $table->string('channel', 16);
                $table->dateTime('sent_at')->nullable();
                $table->string('provider_status', 32)->nullable();
                $table->string('error', 255)->nullable();
                $table->timestamps();

                $table->index(['workflow_id', 'recipient_type'], 'nd_workflow_recipient_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_deliveries');
        if (Schema::hasColumn('exception_workflows', 'teacher_user_id')) {
            Schema::table('exception_workflows', function (Blueprint $table) {
                $table->dropIndex('ew_status_teacher_idx');
                $table->dropColumn(['teacher_user_id', 'teacher_confirmed_at', 'offered_at', 'failed_picks', 'escalated_at', 'escalation_reason']);
            });
        }
    }
};
