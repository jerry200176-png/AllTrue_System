<?php

namespace App\Http\Controllers;

use App\Models\Campus;
use App\Services\ParentBinding\TelegramBindCodeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

class TelegramWebhookController extends Controller
{
    public const BINDING_TRUST_VERIFIED_GUARDIAN = 'verified_guardian';

    /** #1139 activation gate: the one-time code from a verified guardian link is the only bind path (pinned by TelegramWebhookSecurityTest). */
    public function bindingTrust(): string
    {
        return self::BINDING_TRUST_VERIFIED_GUARDIAN;
    }

    public function handle(Request $request, string $code)
    {
        $code = trim($code);
        if ($code === '') {
            return response('Missing campus code', 400);
        }

        $campus = Campus::where('code', $code)->first();
        if (!$campus && ctype_digit($code)) {
            $campus = Campus::find((int) $code);
        }
        if (!$campus) {
            return response('Unknown campus', 404);
        }

        $botToken = trim((string) ($campus->TelegramToken ?? ''));
        if ($botToken === '') {
            return response('Telegram bot not configured for this campus', 503);
        }

        // SEC-AUDIT (#1021): fail CLOSED — Telegram setWebhook secret_token must match
        // header X-Telegram-Bot-Api-Secret-Token (constant-time compare).
        $webhookSecret = trim((string) ($campus->TelegramWebhookSecret ?? ''));
        if ($webhookSecret === '') {
            Log::warning('telegram.webhook.no_secret', ['campus_id' => $campus->id, 'code' => $code]);
            return response('Webhook not configured', 503);
        }
        $headerSecret = $request->header('X-Telegram-Bot-Api-Secret-Token');
        if (!is_string($headerSecret) || !hash_equals($webhookSecret, $headerSecret)) {
            return response('Invalid secret token', 403);
        }

        $update = $request->json()->all();
        if (!isset($update['message']['chat']['id'])) {
            return response('ok', 200);
        }

        $message = $update['message'];
        $id = $message['chat']['id'];
        if ((!is_int($id) && !is_string($id)) || !is_string($message['text'] ?? '')) {
            return response('ok', 200);
        }
        $chatId = (string) $id;
        $recvText = trim($message['text'] ?? '');

        $sendMessage = static function (string $chatIdTo, string $message) use ($botToken): void {
            try {
                $response = Http::timeout(15)
                    ->asJson()
                    ->post("https://api.telegram.org/bot{$botToken}/sendMessage", [
                        'chat_id' => $chatIdTo,
                        'text' => $message,
                    ]);
                if (!$response->successful()) {
                    Log::warning('Telegram sendMessage returned non-2xx', [
                        'status' => $response->status(),
                    ]);
                }
            } catch (\Throwable $e) {
                Log::warning('Telegram sendMessage failed: ' . preg_replace('#bot\\d+:[A-Za-z0-9_-]+#', 'bot[REDACTED]', str_replace($botToken, '[REDACTED]', $e->getMessage())));
            }
        };

        // #1139: `/start <code>` is the only bind path; names are never trusted.
        if (!preg_match('/^\/start(?:@\w+)?\s+([A-Za-z0-9_-]{6,32})$/', $recvText, $m)) {
            $sendMessage($chatId, "請從家長入口取得「Telegram 綁定碼」，再傳送「/start 綁定碼」給本機器人（不接受學生姓名）。");
            return response('ok', 200);
        }

        // 10 attempts / 10 min per chat so a code cannot be guessed.
        if (!RateLimiter::attempt('tg-bind:' . $campus->id . ':' . $chatId, 10, static fn () => true, 600)) {
            $sendMessage($chatId, '嘗試次數過多，請 10 分鐘後再試。');
            return response('ok', 200);
        }

        try {
            $codes = app(TelegramBindCodeService::class);
            $sender = $message['from']['id'] ?? null;
            if (($message['chat']['type'] ?? null) !== 'private' || (!is_int($sender) && !is_string($sender))
                || (string) $sender !== $chatId || ($message['from']['is_bot'] ?? false)) {
                // A code disclosed to a group is spent. Never reveal the student's name there.
                $codes->redeem($m[1], (int) $campus->id);
                return response('ok', 200);
            }

            $result = $codes->redeemAndBind($m[1], (int) $campus->id, $chatId);
            if (!$result) {
                $sendMessage($chatId, '這個綁定碼已經不能用了，請回到家長入口重新取得。');
                return response('ok', 200);
            }

            $reply = match ($result['outcome']) {
                'bound' => ' 綁定成功',
                'existing' => ' 已綁定此 Telegram',
                'reverified' => ' 已在這個 Telegram 重新驗證，不需要解除綁定。',
                'full' => ' 的通知名額已滿（最多三個 Telegram），請洽櫃台。',
            };
            $sendMessage($chatId, $result['student']->name . $reply);
        } catch (\Throwable $e) {
            Log::error('Telegram bind save failed', ['exception_class' => $e::class]);
            $sendMessage($chatId, '還沒綁定成功，請重新取得綁定碼再試，或請櫃台幫忙');
        }

        return response('ok', 200);
    }
}
