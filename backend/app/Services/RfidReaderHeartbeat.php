<?php

namespace App\Services;

use App\Models\Campus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** A short-lived receipt for one campus, never a device credential or attendance event. */
final class RfidReaderHeartbeat
{
    private function key(Campus $campus): string
    {
        // After rotation even a concurrent write using the old credential is invisible.
        return 'reader-heartbeat:'.$campus->getKey().':'.hash_hmac(
            'sha256', (string) $campus->Token, (string) config('app.key')
        );
    }

    public function record(Campus $campus): bool
    {
        return Cache::put($this->key($campus), (string) Str::uuid(), 60);
    }

    public function latest(Campus $campus): ?string
    {
        return Cache::get($this->key($campus));
    }
}
