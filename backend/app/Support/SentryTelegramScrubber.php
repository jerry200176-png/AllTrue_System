<?php

namespace App\Support;

use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;

final class SentryTelegramScrubber
{
    public const TOKEN_PATTERN = '#bot\d+(?::|%3[aA])[A-Za-z0-9_-]+#';

    public const REDACTED = 'bot[REDACTED]';

    public static function scrubString(string $value): string
    {
        return (string) preg_replace(self::TOKEN_PATTERN, self::REDACTED, $value);
    }

    public static function scrubBreadcrumb(Breadcrumb $breadcrumb): Breadcrumb
    {
        $message = $breadcrumb->getMessage();
        if ($message !== null) {
            $scrubbedMessage = self::scrubString($message);
            if ($scrubbedMessage !== $message) {
                $breadcrumb = $breadcrumb->withMessage($scrubbedMessage);
            }
        }

        foreach ($breadcrumb->getMetadata() as $key => $value) {
            $scrubbedValue = self::scrubValue($value);
            if ($scrubbedValue !== $value) {
                $breadcrumb = $breadcrumb->withMetadata((string) $key, $scrubbedValue);
            }
        }

        return $breadcrumb;
    }

    public static function scrubTransaction(Event $transaction, ?EventHint $hint = null): Event
    {
        foreach ($transaction->getSpans() as $span) {
            $description = $span->getDescription();
            if ($description !== null) {
                $scrubbedDescription = self::scrubString($description);
                if ($scrubbedDescription !== $description) {
                    $span->setDescription($scrubbedDescription);
                }
            }

            $data = $span->getData();
            if ($data !== []) {
                $scrubbedData = self::scrubArray($data);
                if ($scrubbedData !== $data) {
                    $span->setData($scrubbedData);
                }
            }
        }

        return $transaction;
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @return array<array-key, mixed>
     */
    private static function scrubArray(array $items): array
    {
        $scrubbed = [];
        foreach ($items as $k => $v) {
            $scrubbed[$k] = self::scrubValue($v);
        }

        return $scrubbed;
    }

    private static function scrubValue(mixed $value): mixed
    {
        if (is_string($value)) {
            return self::scrubString($value);
        }

        if (is_array($value)) {
            return self::scrubArray($value);
        }

        return $value;
    }
}
