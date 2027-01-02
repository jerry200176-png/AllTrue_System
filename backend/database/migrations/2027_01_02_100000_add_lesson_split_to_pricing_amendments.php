<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('student_class_pricing_amendments', fn (Blueprint $table) => $table->json('lesson_split')->nullable());
    }

    public function down(): void
    {
        // Refuse before any DDL. Keep a first writer from committing between the check and the drop.
        $unused = static fn () => throw_if(
            DB::table('student_class_pricing_amendments')->useWritePdo()->whereNotNull('lesson_split')->exists(),
            RuntimeException::class, 'Retain lesson pricing history. Roll back code and keep the additive schema.'
        );
        $unused();
        $mysql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
        if ($mysql) DB::statement('LOCK TABLES student_class_pricing_amendments WRITE');
        try {
            $unused();
            Schema::table('student_class_pricing_amendments', fn (Blueprint $table) => $table->dropColumn('lesson_split'));
        } finally {
            if ($mysql) DB::statement('UNLOCK TABLES');
        }
    }
};
