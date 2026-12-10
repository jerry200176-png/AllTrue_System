<?php

namespace App\Services\Billing;

use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class FeeLedgerRequests
{
    /**
     * Reserve the request and create its records in one transaction. The unique key serializes concurrent retries.
     *
     * @param  Closure(): (list<int>|null)  $create
     * @return list<int>|null
     */
    public static function store(?string $requestUuid, int $campusId, int $actorId, array $payload, Closure $create): ?array
    {
        if ($requestUuid === null) {
            return DB::transaction($create);
        }
        if (!Str::isUuid($requestUuid)) {
            throw ValidationException::withMessages(['Idempotency-Key' => '送出識別碼格式錯誤。']);
        }

        $scope = ['campus_id' => $campusId, 'created_by' => $actorId, 'request_uuid' => strtolower($requestUuid)];
        $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($scope, $hash, $create) {
            DB::table('fee_ledger_requests')->upsert(
                [$scope + ['payload_hash' => $hash, 'created_at' => now()]], array_keys($scope), ['request_uuid'],
            );
            $requests = DB::table('fee_ledger_requests')->where($scope);
            $existing = $requests->lockForUpdate()->firstOrFail();

            if (!hash_equals($existing->payload_hash, $hash)) {
                throw new HttpResponseException(response()->json([
                    'message' => '先前送出的內容和這次不同。請先核對代收代付紀錄。',
                    'code' => 'fee_ledger_request_conflict',
                ], 409));
            }
            if ($existing->record_ids !== null) {
                return json_decode($existing->record_ids, true, 512, JSON_THROW_ON_ERROR);
            }

            $ids = $create();
            if ($ids === null) {
                $requests->delete();
            } else {
                $requests->update(['record_ids' => json_encode($ids, JSON_THROW_ON_ERROR)]);
            }

            return $ids;
        }, 3);
    }
}
