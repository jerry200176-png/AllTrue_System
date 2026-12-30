<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** Rolls a transaction back and still hands its answer over: a preview that ran the real write, or a refusal found after it. */
final class RollbackWithResult extends \RuntimeException
{
    /** @param array{status: int, body: array<string, mixed>} $result */
    public function __construct(private readonly array $result)
    {
        parent::__construct('Rolled back on purpose.');
    }

    /**
     * @param \Closure(): array{status: int, body: array<string, mixed>} $work
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function transaction(\Closure $work): array
    {
        try {
            return DB::transaction($work, DeadlockRetry::ATTEMPTS);
        } catch (RollbackWithResult $rolledBack) {
            return $rolledBack->result;
        }
    }
}
