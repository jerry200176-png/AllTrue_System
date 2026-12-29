<?php

namespace App\Services\Line;

use App\Models\SecurityAuditEvent;
use App\Models\StudentLineBinding;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * "Push to a student's parents": who the parents are (verified, same-campus bindings) and the
 * delivery audit trail. How a message is actually sent (and what a failure means) stays with the
 * caller's $send closure, which should go through LinePush.
 */
class ParentLinePush
{
    /** @return Collection<int, StudentLineBinding> */
    public function bindings(int $studentId, int $campusId): Collection
    {
        return StudentLineBinding::query()->where('student_id', $studentId)
            ->whereNotNull('verified_at') // = scopeVerified()
            ->where('campus_id', $campusId)
            ->get();
    }

    /** Internal only. The LINE access token must never enter a preview response. */
    public function paymentPlan(int $studentId, int $campusId): array
    {
        $route = $this->billingRoute($studentId, $campusId);
        if ($route) {
            return [$route, collect(), '', $route->block];
        }
        $bindings = $this->bindings($studentId, $campusId);
        $token = (string) DB::table('Campus')->where('id', $campusId)->value('messaging_channel_token');

        return [null, $bindings, $token, $this->paymentDeliveryBlock($bindings, $token)];
    }

    private function billingRoute(int $studentId, int $campusId): ?object
    {
        return app()->bound('billing.telegram') ? app('billing.telegram')($studentId, $campusId) : null;
    }

    /** Any binding change, even a one-for-one replacement, requires a fresh confirmation. */
    public function slipRecipients(int $studentId, int $campusId): array
    {
        if ($route = $this->billingRoute($studentId, $campusId)) {
            return ['parent_line_bound' => $route->channels['line'], 'recipient_count' => $route->total,
                'delivery_channels' => $route->channels, 'recipient_snapshot' => $route->digest];
        }
        $bindings = $this->bindings($studentId, $campusId);

        return [
            'parent_line_bound' => $bindings->count(),
            'recipient_snapshot' => $this->recipientSnapshot($bindings),
        ];
    }

    public function recipientSnapshot(Collection $bindings): string
    {
        $ids = $bindings->pluck('line_user_id', 'id')->sortKeys()->all();

        return hash_hmac('sha256', json_encode(['slip-recipients', $ids], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    /** The home page sends the full student's notice rather than a single document. */
    public function noticeSnapshot(int $studentId, int $campusId, Collection $bindings, string $message, ?string $digest = null): string
    {
        return hash_hmac('sha256', json_encode([
            'tuition-notice', $studentId, $campusId, $digest ?? $this->recipientSnapshot($bindings), $message,
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    /**
     * Manual payments use the branch channel. A missing channel cannot be fixed by binding again.
     * Check this before taking a replay lock or storing a slip image. Never return channel credentials.
     *
     * @param  Collection<int, StudentLineBinding>  $bindings
     * @return array{code: string, message: string}|null
     */
    public function paymentDeliveryBlock(Collection $bindings, string $channel): ?array
    {
        if ($bindings->isEmpty()) {
            return [
                'code' => 'no_verified_campus_parent',
                'message' => '目前找不到這位學生在本校已驗證的家長 LINE。若剛綁定，請重新查詢。',
            ];
        }
        if (trim($channel) === '') {
            return [
                'code' => 'campus_line_unavailable',
                'message' => '家長已綁定，但分校 LINE 發送設定尚未完成。請洽管理員，不用重新綁定。',
            ];
        }

        return null;
    }

    /**
     * A timed-out push may have reached LINE. Retain the caller's replay guard
     * unless every attempt is known to have been rejected, like TelegramBillingRoute.
     *
     * @param  Collection<int, StudentLineBinding>  $bindings
     * @param  list<array<string, mixed>>  $messages
     * @return array{sent: int, uncertain: bool}
     */
    public function deliverPayment(Collection $bindings, int $studentId, int $campusId, string $kind, string $token, array $messages): array
    {
        $uncertain = false;
        $snapshot = $this->recipientSnapshot($bindings);
        $sent = $this->deliver($bindings, $studentId, $campusId, $kind,
            function (StudentLineBinding $binding) use ($token, $messages, $studentId, $campusId, $snapshot, &$uncertain): ?bool {
                try {
                    [$route, $fresh, $channel, $block] = $this->paymentPlan($studentId, $campusId);
                    if ($route || $block || $channel !== $token || $this->recipientSnapshot($fresh) !== $snapshot) {
                        return false;
                    }
                    $response = app(LinePush::class)->send($token, (string) $binding->line_user_id, $messages, 8);
                    if ($response->successful()) {
                        return true;
                    }
                    if ($response->clientError() && $response->status() !== 408) {
                        return false;
                    }
                } catch (\Throwable) {
                    // Missing acknowledgement. Do not retry or put the payload in a log.
                }
                $uncertain = true;

                return null;
            });

        return compact('sent', 'uncertain');
    }

    /**
     * Send to each binding via $send(binding) (null means unconfirmed), append one notification.delivery audit event each.
     *
     * @param  Collection<int, StudentLineBinding>  $bindings
     * @param  callable(StudentLineBinding): ?bool  $send
     * @return int number delivered
     */
    public function deliver(Collection $bindings, int $studentId, int $campusId, string $notificationType, callable $send): int
    {
        $sent = 0;
        foreach ($bindings as $binding) {
            $delivered = $send($binding);
            $outcome = $delivered === null ? 'unknown' : ($delivered ? 'success' : 'failure');
            SecurityAuditEvent::append('notification.delivery', $outcome, [
                'campus_id' => $campusId,
                'subject_type' => 'student',
                'subject_id' => $studentId,
                'binding_id' => $binding->getKey(),
            ], [
                'method' => 'line_push',
                'notification_type' => $notificationType,
                'delivery_status' => $delivered === null ? 'unknown' : ($delivered ? 'delivered' : 'failed'),
                'binding_verified' => true,
            ]);
            if ($delivered) {
                $sent++;
            }
        }

        return $sent;
    }
}
