<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PB-05 (#1441): one-time LINE pairing codes issued by staff for one student.
 * Only the sha256 of the code is kept; the raw code, the message text and the LINE user id are never stored here.
 * No foreign keys, like student_line_bindings. Nothing reads this table until the pairing feature flag is on.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pairing_credentials')) {
            return;
        }
        Schema::create('pairing_credentials', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('campus_id');
            $table->char('token_hash', 64)->unique('pairing_credentials_token_hash_unique');
            $table->timestamp('expires_at')->nullable(); // always set by the issuer; nullable only to avoid MySQL's implicit timestamp default
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('used_at')->nullable();
            $table->unsignedBigInteger('binding_id')->nullable(); // the student_line_bindings row this code created
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('revoked_by')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['student_id', 'campus_id'], 'pairing_credentials_student_campus_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pairing_credentials');
    }
};
