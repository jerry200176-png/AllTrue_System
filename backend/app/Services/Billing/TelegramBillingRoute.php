<?php

namespace App\Services\Billing;

use App\Models\{Campus, Guardian, SecurityAuditEvent};
use App\Services\Line\{LinePush, ParentLinePush};
use App\Services\ParentBinding\VerifiedTelegramRecipients;
use App\Support\LineNotifySettings;
use Closure;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Throwable;

/** AT#6818. One private destination per parent. Callers own authorization, document snapshots and replay guards. */
final readonly class TelegramBillingRoute
{
    public int $total;
    public array $channels;
    public string $digest;
    public ?array $block;

    private function __construct(
        private int $studentId,
        private int $campusId,
        private array $targets,
        private array $tokens,
    ) {
        $this->channels = array_map('count', $targets);
        $this->total = array_sum($this->channels);
        $this->block = match (true) {
            $this->total === 0 => ['code' => 'no_eligible_billing_parent', 'message' => '本校已綁定的家長目前沒有可接收學費通知的有效授權，請確認通知意願與監護關係。'],
            $this->channels['telegram'] && $tokens['telegram'] === '' => ['code' => 'campus_telegram_unavailable', 'message' => '請先確認分校的 Telegram 發送設定，再傳給家長。'],
            $this->channels['line'] && $tokens['line'] === '' => ['code' => 'campus_line_unavailable', 'message' => '部分家長使用 LINE，請先確認分校的 LINE 發送設定。'],
            default => null,
        };
        $this->digest = hash_hmac('sha256', json_encode([
            'billing-route-v1', $studentId, $campusId, $targets, $tokens,
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    public static function forStudent(int $studentId, int $campusId): ?self
    {
        $telegram = [];
        $seen = [];
        // Financial notices require an explicit campus opt-in. A global flag must never switch every school.
        $enabled = $campusId > 0 && LineNotifySettings::enabled($campusId, 'billing_telegram');
        $verified = $enabled ? app(VerifiedTelegramRecipients::class)->forStudent($studentId, $campusId) : [];
        foreach ($verified as $row) {
            $line = $row['line_user_id'];
            // The first verified slot wins if one parent has more than one private chat.
            if (isset($telegram[$line]) || isset($seen[$row['chat_id']])) continue;
            $seen[$row['chat_id']] = true;
            $telegram[$line] = ['to' => $row['chat_id'], 'binding' => 'telegram:' . $row['link_id'], 'guardian' => $row['guardian_id']];
        }


        $bindings = app(ParentLinePush::class)->bindings($studentId, $campusId);
        if (!$telegram && $bindings->isEmpty()) return null;
        $guardians = Guardian::whereIn('line_user_id', $bindings->pluck('line_user_id'))
            ->with(['studentGuardians' => fn ($q) => $q->where('student_id', $studentId)])
            ->get()->keyBy(fn ($g) => strtolower($g->line_user_id));
        $line = [];
        foreach ($bindings as $binding) {
            $id = (string) $binding->line_user_id;
            if (trim($id) === '' || isset($telegram[$id]) || isset($line[$id])) continue;
            // Keep verified legacy LINE bindings. A known guardian must still have this student's permission.
            $guardian = $guardians->get(strtolower($id));
            /** @var \App\Models\StudentGuardian|null $link */
            $link = $guardian?->studentGuardians->first();
            if ($guardian && ($guardian->line_user_id !== $id || !$link || !$link->isAccessGranted() || $link->revoked_at
                || !$link->notify_tuition || (int) $link->campus_id !== $campusId
                || ($link->student_line_binding_id !== null && (int) $link->student_line_binding_id !== (int) $binding->getKey()))) continue;
            $line[$id] = ['to' => $id, 'binding' => $binding->getKey(), 'verified' => $binding->getRawOriginal('verified_at'),
                'guardian' => $guardian?->getKey(), 'link' => $link?->getKey()];
        }
        // A null route delegates to the original LINE sender. Never give it a filtered-out binding.
        if (!$telegram && count($line) === $bindings->count()) return null;
        ksort($telegram, SORT_STRING);
        ksort($line, SORT_STRING);
        $campus = Campus::query()->find($campusId, ['TelegramToken', 'messaging_channel_token']);

        return new self($studentId, $campusId, ['telegram' => $telegram, 'line' => $line], [
            'telegram' => $telegram ? trim((string) $campus?->TelegramToken) : '',
            'line' => $line ? trim((string) $campus?->messaging_channel_token) : '',
        ]);
    }

    /** @return array{sent:int,total:int,attempted:int,uncertain:bool} */
    public function deliver(string $kind, array $lineMessages, ?UploadedFile $image = null, ?Closure $stillCurrent = null): array
    {
        $result = ['sent' => 0, 'total' => $this->total, 'attempted' => 0, 'uncertain' => false];
        if ($this->block) return $result;
        try {
            $payload = $this->channels['telegram'] ? self::telegramPayload($lineMessages, $image) : [];
        } catch (Throwable) {
            return $result;
        }
        if ($payload === null) return $result;

        foreach ($this->targets as $channel => $rows) {
            foreach ($rows as $target) {
                try {
                    if ($stillCurrent && $stillCurrent() !== true) return $result;
                    $fresh = self::forStudent($this->studentId, $this->campusId);
                    if (!$fresh || $fresh->block || !hash_equals($this->digest, $fresh->digest)) return $result;
                } catch (Throwable) {
                    return $result;
                }

                ++$result['attempted'];
                try {
                    $response = $this->push($channel, $target['to'], $lineMessages, $payload);
                    $ok = $response->successful() && ($channel === 'line' || $response->json('ok') === true);
                    $rejected = ($response->clientError() && $response->status() !== 408)
                        || ($channel === 'telegram' && $response->successful() && $response->json('ok') === false);
                } catch (Throwable) {
                    // The provider may already have accepted the request. Never log the URL or replay on LINE.
                    $ok = $rejected = false;
                }
                if ($ok) ++$result['sent'];
                if (!$ok && !$rejected) $result['uncertain'] = true;
                SecurityAuditEvent::append('notification.delivery', $ok ? 'success' : 'failure', [
                    'campus_id' => $this->campusId, 'subject_type' => 'student', 'subject_id' => $this->studentId,
                    'binding_id' => $target['binding'],
                ], [
                    'method' => $channel . '_push', 'binding_verified' => true, 'notification_type' => $kind,
                    'delivery_status' => $ok ? 'delivered' : ($rejected ? 'failed' : 'unknown'),
                ]);
            }
        }

        return $result;
    }

    /** Only the text nodes emitted by ReceiptLineMessage and the bill's own text. Never send image URLs to Telegram. */
    private static function telegramPayload(array $messages, ?UploadedFile $image): ?array
    {
        $parts = [];
        foreach ($messages as $message) {
            $type = $message['type'] ?? null;
            if ($type === 'image' && $image) continue;
            if ($type === 'flex') {
                $nodes = $message['contents']['body']['contents'] ?? null;
                if (!$nodes || !is_array($nodes)) return null;
            } else {
                $nodes = [$message];
            }
            foreach ($nodes as $node) {
                if ($type === 'flex' && ($node['type'] ?? null) === 'separator') continue;
                if (($node['type'] ?? null) !== 'text' || !is_string($node['text'] ?? null)) return null;
                $parts[] = $node['text'];
            }
        }
        $text = implode("\n", $parts);
        if (trim($text) === '') return null;
        $length = strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')) / 2;
        if ($image && $length <= 1024) {
            $mime = $image->getMimeType();
            if (!$image->isValid() || !in_array($mime, ['image/jpeg', 'image/png'], true) || !$image->getSize()
                || $image->getSize() > 1048576 || !($bytes = $image->get())) return null;
            return ['sendPhoto', ['caption' => $text], ['photo', $bytes, $mime === 'image/png' ? 'bill.png' : 'bill.jpg']];
        }
        // A single complete file avoids partial sends and truncation at the caption or message limit.
        if ($image || $length > 4096) return ['sendDocument', [], ['document', $text, 'billing.txt']];
        return ['sendMessage', ['text' => $text, 'link_preview_options' => ['is_disabled' => true]], null];
    }

    private function push(string $channel, string $to, array $messages, array $payload): Response
    {
        $http = Http::withoutRedirecting()->connectTimeout(4)->timeout(8);
        if ($channel === 'line') {
            return $http->withToken($this->tokens['line'])->post(LinePush::ENDPOINT, ['to' => $to, 'messages' => $messages]);
        }
        [$method, $fields, $file] = $payload;
        if ($file) $http->attach(...$file);
        return $http->post("https://api.telegram.org/bot{$this->tokens['telegram']}/{$method}", [
            'chat_id' => $to, 'protect_content' => $file ? 'true' : true,
        ] + $fields);
    }
}
