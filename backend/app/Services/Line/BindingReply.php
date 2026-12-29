<?php

namespace App\Services\Line;

use App\Models\SecurityAuditEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** A LINE reply receipt describes the channel only. It says nothing about an individual binding. */
final class BindingReply
{
    private const EVENT = 'line.reply.binding';

    /** @param array<string,mixed> $message */
    public static function send(object $campus, ?string $replyToken, array $message): void
    {
        $token = $campus->messaging_channel_token ?? '';
        $status = null;
        if (!$replyToken) {
            $outcome = 'missing_reply';
        } elseif (!$token) {
            $outcome = 'unconfigured';
        } else {
            // Reply tokens are single-use. Never retry an ambiguous response or fall back to a push.
            try {
                $status = Http::withToken($token)->connectTimeout(3)->timeout(5)
                    ->post('https://api.line.me/v2/bot/message/reply', [
                        'replyToken' => $replyToken,
                        'messages' => [$message],
                    ])->status();
                $outcome = match (true) {
                    $status === 200 => 'accepted',
                    $status === 429 => 'limited',
                    $status >= 400 && $status < 500 && $status !== 408 => 'rejected',
                    default => 'unknown',
                };
            } catch (\Exception) {
                $outcome = 'unknown';
            }
        }
        SecurityAuditEvent::append(self::EVENT, $outcome, ['campus_id' => (int) $campus->id],
            $status === null ? [] : ['http_status' => $status]);
    }

    public static function interrupted(int $campusId): void
    {
        SecurityAuditEvent::append(self::EVENT, 'interrupted', ['campus_id' => $campusId]);
    }

    /** @return list<array{at:string,outcome:string}>|null */
    public static function recent(int $campusId): ?array
    {
        try {
            return DB::table('security_audit_events')
                ->where('campus_id', $campusId)->where('event_type', self::EVENT)
                ->where('occurred_at', '>=', now()->subDay())
                ->orderByDesc('occurred_at')->orderByDesc('id')->limit(3)
                ->get(['occurred_at', 'outcome'])->map(static fn ($event) => [
                    'at' => Carbon::parse($event->occurred_at)->toIso8601String(),
                    'outcome' => $event->outcome,
                ])->all();
        } catch (\Exception) {
            // An unavailable audit store must not take down the existing binding statistics.
            return null;
        }
    }
}
