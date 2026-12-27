<?php

namespace App\Support;

/**
 * #6468: the model is an opt-in trial, separate from the local scheduling rules.
 * Entries are exact server-side user:campus pairs, never two independent lists.
 */
final class AssistantPilot
{
    private const MAX_PAIRS = 5;

    public static function allows(int $userId, int $campusId): bool
    {
        return $userId > 0 && $campusId > 0 && in_array("{$userId}:{$campusId}", self::pairs(), true);
    }

    public static function enabled(): bool
    {
        return self::pairs() !== [];
    }

    /** @return list<string> */
    private static function pairs(): array
    {
        $raw = config('services.openai.assistant_pilot');
        if (!is_string($raw) || $raw === '' || strlen($raw) > 240) {
            return [];
        }
        $pairs = array_map(static fn (string $entry): string => trim($entry, " \t"), explode(',', $raw));
        if (count($pairs) > self::MAX_PAIRS || count(array_unique($pairs)) !== count($pairs)) {
            return [];
        }
        foreach ($pairs as $pair) {
            if (preg_match('/^[1-9][0-9]{0,17}:[1-9][0-9]{0,17}$/D', $pair) !== 1) {
                return []; // a typo must not partially enable the trial
            }
        }

        return $pairs;
    }

    /** The trial can lower, never raise, the existing instance-wide budget.
     * @return array{requests: int, tokens: int}
     */
    public static function limits(): array
    {
        return [
            'requests' => max(0, min(100, (int) config('services.openai.monthly_requests'))),
            'tokens' => max(0, min(100000, (int) config('services.openai.monthly_tokens'))),
        ];
    }
}
