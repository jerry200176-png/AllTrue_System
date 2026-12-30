<?php

namespace App\Services\Scheduling;

use Illuminate\Support\Facades\DB;

/** Acquire before the first snapshot read when attendance or the calendar may create a lesson. */
final class StudentScheduleLock
{
    public static function acquire(int $studentId): void
    {
        DB::table('Student')->where('id', $studentId)->lockForUpdate()->value('id');
    }
}
