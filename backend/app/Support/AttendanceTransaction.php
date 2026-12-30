<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use PDOException;

/** Retry the whole attendance write, never an individual debit or an external action. */
final class AttendanceTransaction
{
    public static function run(Closure $work): mixed
    {
        $attempt = 0;

        return DB::transaction(static function () use ($work, &$attempt) {
            // Laravel only retries at the outermost boundary. The previous attempt
            // has rolled back and the new transaction has not read or locked a row.
            if (++$attempt > 1) usleep(random_int(20000, 60000));

            return $work();
        }, DeadlockRetry::ATTEMPTS);
    }

    public static function request(Closure $work): mixed
    {
        $finished = false;
        try {
            return self::run(static function () use ($work, &$finished) {
                $finished = false;
                $response = $work();
                $finished = true;

                return $response;
            });
        } catch (PDOException $e) {
            // A nested caller still owns its transaction. Never report an error
            // after the write returned (e.g. an after-commit callback) as a refusal.
            if ($finished || DB::transactionLevel() !== 0 || !DeadlockRetry::causedBy($e)) throw $e;

            return response()->json([
                'ok' => false, 'error' => 'attendance_busy',
                'message' => '課堂正在更新，這次出席未儲存，請稍後再試。',
            ], 409);
        }
    }
}
