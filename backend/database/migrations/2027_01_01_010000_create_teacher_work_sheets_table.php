<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('teacher_work_sheets')) {
            return;
        }

        Schema::create('teacher_work_sheets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('campus_id');
            $table->char('year_month', 7);
            $table->unsignedBigInteger('teacher_id');
            $table->unsignedInteger('version');
            $table->json('entries');
            $table->unsignedBigInteger('saved_by');
            $table->dateTime('saved_at');
            $table->unique(['campus_id', 'year_month', 'teacher_id', 'version'], 'work_sheet_scope_version');
        });
    }

    public function down(): void
    {
        // A code rollback must preserve every submitted revision, including the first one.
    }
};
