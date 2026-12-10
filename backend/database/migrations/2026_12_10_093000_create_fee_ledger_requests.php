<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fee_ledger_requests', function (Blueprint $table) {
            $table->unsignedInteger('campus_id');
            $table->unsignedBigInteger('created_by');
            $table->uuid('request_uuid');
            $table->char('payload_hash', 64);
            $table->json('record_ids')->nullable();
            $table->timestamp('created_at');
            $table->primary(['campus_id', 'created_by', 'request_uuid']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_ledger_requests');
    }
};
