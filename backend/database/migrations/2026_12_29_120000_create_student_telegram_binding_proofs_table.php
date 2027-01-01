<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('student_telegram_binding_proofs')) {
            return;
        }

        Schema::create('student_telegram_binding_proofs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('campus_id');
            $table->unsignedBigInteger('guardian_id');
            $table->unsignedBigInteger('link_id');
            $table->unsignedTinyInteger('slot');
            $table->char('recipient_hmac', 64);
            $table->dateTime('verified_at');
            $table->dateTime('revoked_at')->nullable();
            $table->index(['student_id', 'campus_id', 'revoked_at', 'slot'], 'telegram_proofs_student_idx');
            $table->index(['link_id', 'revoked_at'], 'telegram_proofs_link_idx');
        });
    }

    public function down(): void
    {
        // Keep the verification and revocation history on a code rollback.
    }
};
