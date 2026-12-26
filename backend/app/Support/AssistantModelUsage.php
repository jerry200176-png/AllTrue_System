<?php

namespace App\Support;

use App\Models\SystemSetting;
use Illuminate\Support\Facades\DB;

/**
 * #6468: how much the assistant's model was used this month, all campuses together. One JSON row in system_settings (no
 * migration); a new month starts from zero. Counts and an error code only: no sentence, no campus, no person.
 *
 * @phpstan-type Usage array{month: string, requests: int, tokens: int, last_error: string|null, last_error_at: string|null}
 */
final class AssistantModelUsage
{
    private const KEY = 'assistant_model_usage';

    /** Counts one request before it is sent, so parallel requests cannot pass the cap. False = the cap is reached. */
    public static function reserve(): bool
    {
        return self::change(static function (array $usage): ?array {
            if ($usage['requests'] >= (int) config('services.openai.monthly_requests') || $usage['tokens'] >= (int) config('services.openai.monthly_tokens')) {
                return null;
            }

            return ['requests' => $usage['requests'] + 1] + $usage;
        });
    }

    public static function addTokens(int $tokens): void
    {
        self::change(static fn (array $usage): array => ['tokens' => $usage['tokens'] + max(0, $tokens)] + $usage);
    }

    /** @param string $code a fixed word such as "timeout" or "http_401", never a message from the provider */
    public static function failed(string $code): void
    {
        self::change(static fn (array $usage): array => ['last_error' => $code, 'last_error_at' => now()->toIso8601String()] + $usage);
    }

    /** @return Usage */
    public static function current(): array
    {
        return self::read(SystemSetting::get(self::KEY));
    }

    /** @param callable(Usage): (array<string, mixed>|null) $change */
    private static function change(callable $change): bool
    {
        return DB::transaction(static function () use ($change): bool {
            DB::table('system_settings')->insertOrIgnore(['key' => self::KEY, 'value' => '{}', 'created_at' => now(), 'updated_at' => now()]);
            $new = $change(self::read(SystemSetting::query()->whereKey(self::KEY)->lockForUpdate()->value('value')));
            if ($new === null) {
                return false;
            }
            SystemSetting::set(self::KEY, json_encode($new));

            return true;
        });
    }

    /** @return Usage */
    private static function read(mixed $value): array
    {
        $saved = json_decode((string) $value, true) ?: [];
        $month = now()->format('Y-m');
        $same = ($saved['month'] ?? null) === $month;

        return [
            'month' => $month,
            'requests' => $same ? (int) ($saved['requests'] ?? 0) : 0,
            'tokens' => $same ? (int) ($saved['tokens'] ?? 0) : 0,
            'last_error' => $saved['last_error'] ?? null, // kept over the month: it says since when it is broken
            'last_error_at' => $saved['last_error_at'] ?? null,
        ];
    }
}
