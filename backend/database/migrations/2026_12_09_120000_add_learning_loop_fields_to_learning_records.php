<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive (TrueFit V1, #4970): the teacher's learning loop on the 學習評量表.
 * StuckPoints 卡在哪裡 / Remedy 這次怎麼補強 / NextCheck 下次要驗收什麼 /
 * CheckResult = result of a previous record's NextCheck (independent | hinted | not_yet);
 * CheckOfRecordID = which record that result grades; CheckedText / CheckedRemedy = copies of that record's NextCheck
 * and Remedy when graded (#6094). Seven nullable columns, no default, no index, no backfill. Teacher-internal: hidden from parents.
 */
return new class extends Migration
{
    private const TEXT_COLUMNS = ['StuckPoints', 'Remedy', 'NextCheck', 'CheckedText', 'CheckedRemedy'];

    public function up(): void
    {
        if (!Schema::hasTable('LearningRecord')) {
            return;
        }
        foreach (self::TEXT_COLUMNS as $column) {
            if (!Schema::hasColumn('LearningRecord', $column)) {
                Schema::table('LearningRecord', fn (Blueprint $table) => $table->text($column)->nullable());
            }
        }
        if (!Schema::hasColumn('LearningRecord', 'CheckResult')) {
            Schema::table('LearningRecord', fn (Blueprint $table) => $table->string('CheckResult', 16)->nullable());
        }
        if (!Schema::hasColumn('LearningRecord', 'CheckOfRecordID')) {
            Schema::table('LearningRecord', fn (Blueprint $table) => $table->unsignedBigInteger('CheckOfRecordID')->nullable());
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('LearningRecord')) {
            return;
        }
        foreach ([...self::TEXT_COLUMNS, 'CheckResult', 'CheckOfRecordID'] as $column) {
            if (Schema::hasColumn('LearningRecord', $column)) {
                Schema::table('LearningRecord', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
