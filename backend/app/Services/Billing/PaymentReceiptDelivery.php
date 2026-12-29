<?php

namespace App\Services\Billing;

use App\Models\{Payment, PaymentReport, SecurityAuditEvent};
use App\Services\Line\{LinePush, ParentLinePush, ReceiptLineMessage};
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/** #6815 One explicit confirmation per receipt. Never charge, register, or mutate a payment here. */
final class PaymentReceiptDelivery
{
    public function __construct(private ParentLinePush $parents, private LinePush $line) {}

    /** Re-read the authorized projection, without taking a send lock or making a network request. */
    private function inspect(Closure $load): JsonResponse|array
    {
        $data = $load();
        if ($data instanceof JsonResponse) return $data;
        [$report, $receipt, $campusId, $channel, $actorId, $sourceVerified] = $data;
        $studentId = (int) $report->StudentID;
        $route = app()->bound('billing.telegram') ? app('billing.telegram')($studentId, $campusId) : null;
        $bindings = $route ? collect() : $this->parents->bindings($studentId, $campusId)
            ->filter(fn ($b) => trim((string) $b->line_user_id) !== '')->uniqueStrict('line_user_id');
        $total = $route->total ?? $bindings->count();
        $payment = $this->matchedPayment($report);
        $block = $route?->block;
        $messages = [];
        if (!$sourceVerified || !$payment || $campusId <= 0 || $receipt['billing_mode_changed']
            || in_array('日期未記錄', array_column($receipt['session_dates'], 'date'), true)) {
            $block = ['code' => 'receipt_needs_review', 'message' => '請先核對收據、原帳單與實收款項，再傳給家長。'];
        } elseif (!$total) {
            $block = ['code' => 'no_verified_campus_parent', 'message' => '尚未查到這位學生在本校已驗證的家長聯絡方式。若剛綁定，請重新查詢。'];
        } elseif (!$route && trim($channel) === '') {
            $block = ['code' => 'campus_line_unavailable', 'message' => '家長已綁定。請洽管理員確認分校 LINE 發送設定，不用重新綁定。'];
        } elseif (!$block && !($messages = ReceiptLineMessage::build($receipt))) {
            $block = ['code' => 'receipt_too_long', 'message' => '收據明細超過訊息長度，未傳送。請改用複製文字。'];
        }

        // Bind the actual rendered content, payment identity and recipient set to this preview.
        // Do not reveal parent identifiers or accept a client-supplied message or recipient.
        $version = $block ? null : hash_hmac('sha256', json_encode([
            'payment-receipt', $report->id, $report->invoice?->id, $report->StudentClassID, $payment->id,
            $campusId, $studentId, $actorId, $route->digest ?? $bindings->pluck('line_user_id', 'id')->sortKeys()->all(), $messages,
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));
        return compact('report', 'receipt', 'campusId', 'channel', 'actorId', 'studentId', 'bindings',
            'route', 'total', 'block', 'messages', 'version');
    }

    public function respond(Closure $load, ?string $confirmed): JsonResponse
    {
        $check = $this->inspect($load);
        if ($check instanceof JsonResponse) return $check;
        ['report' => $report, 'receipt' => $receipt, 'campusId' => $campusId, 'channel' => $channel,
            'actorId' => $actorId, 'studentId' => $studentId, 'bindings' => $bindings, 'total' => $total,
            'route' => $route, 'block' => $block, 'messages' => $messages, 'version' => $version] = $check;
        $key = 'receipt_parent_sent:' . $report->id;
        $recent = ['code' => 'receipt_recently_sent', 'message' => '收據正在傳送或剛傳過。請先向家長核對，10 分鐘內不會重複傳送。'];
        if (!$block && Cache::has($key)) {
            $block = $recent;
            $version = null;
        }
        if ($confirmed === null) {
            return response()->json($receipt + ['parent_delivery' => [
                'eligible' => !$block, 'code' => $block['code'] ?? null, 'message' => $block['message'] ?? null,
                'recipient_count' => $total, 'snapshot' => $version, 'channels' => $route->channels ?? ['telegram' => 0, 'line' => $total],
            ]]);
        }
        if ($block) return response()->json($block, $block === $recent ? 409 : 422);
        if (!hash_equals((string) $version, $confirmed)) {
            return response()->json(['code' => 'receipt_changed', 'message' => '收據或收件人已變動，未傳送。請重新查詢後再確認。'], 409);
        }
        if (!Cache::add($key, 1, now()->addMinutes(10))) return response()->json($recent, 409);

        // Re-authorize the payment, audience and content between pushes on either route.
        $stillCurrent = function () use ($load, $confirmed, $channel): bool {
            $fresh = $this->inspect($load);
            return is_array($fresh) && !$fresh['block'] && hash_equals($confirmed, (string) $fresh['version'])
                && hash_equals($channel, $fresh['channel']);
        };
        $kind = 'payment_receipt_manual';
        if ($route) {
            $result = $route->deliver($kind, $messages, null, $stillCurrent);
            $sent = $result['sent'];
            $attempted = $result['attempted'];
            $uncertain = $result['uncertain'] ? max(1, $attempted - $sent) : 0;
        } else {
            $uncertain = $attempted = 0;
            $stopped = false;
            $sent = $this->parents->deliver($bindings, $studentId, $campusId, $kind,
                function ($binding) use ($channel, $messages, $stillCurrent, &$uncertain, &$attempted, &$stopped) {
                    if ($stopped || ($attempted && !$stillCurrent())) {
                        $stopped = true;
                        return false;
                    }
                    ++$attempted;
                    try {
                        $response = $this->line->send($channel, $binding->line_user_id, $messages, 8);
                        if ($response->successful()) return true;
                        if ($response->clientError() && $response->status() !== 408) return false;
                    } catch (\Throwable) {
                        // A timeout after acceptance is possible. Never retry or log the payload.
                    }
                    ++$uncertain;
                    return false;
                });
        }
        SecurityAuditEvent::append('payment_receipt.manual_send', $sent ? 'success' : 'failure', [
            'campus_id' => $campusId, 'subject_type' => 'payment_report', 'subject_id' => $report->id,
            'actor_type' => 'user', 'actor_id' => $actorId,
        ], ['row_count' => $sent, 'method' => $route ? 'telegram_preferred' : 'line_push', 'attempt_count' => $attempted,
            'delivery_status' => $uncertain ? 'unknown' : ($sent === $total ? 'delivered' : ($sent ? 'partial' : 'failed'))]);

        $counts = compact('sent', 'total', 'uncertain');
        if ($sent) return response()->json($counts);
        if ($uncertain) {
            return response()->json($counts + ['code' => 'delivery_unknown', 'message' => '無法確認傳送結果，請先向家長核對，避免重複傳送。'], 502);
        }
        Cache::forget($key); // Only explicit rejections for every recipient allow an immediate retry.
        return response()->json($counts + ['code' => 'delivery_unavailable', 'message' => '這次傳送未成功，請先確認分校的傳送設定。'], 502);
    }

    /** Match this receipt's cash, including a partial payment. Stored invoice totals do not prove receipt. */
    private function matchedPayment(PaymentReport $report): ?Payment
    {
        $bill = $report->invoice;
        $course = $report->studentClass;
        if (!$bill || !$course || !$report->student || !$report->confirmed_at || $report->voided_at
            || $report->status !== 'confirmed' || $course->isTerminalMoneyClosure()
            // A legacy import may have inferred the date and assumed cash from a paid flag.
            || (!$report->confirmed_by && filled($report->backfill_note))
            || in_array($bill->Status, ['void', 'cancelled', 'estimate'], true)) return null;

        $rows = $bill->payments;
        if ($rows->contains(fn ($row) => Payment::reversesReport($row, $report->id)
            || Payment::isUnlinkedLegacyReversal($row) || $row->Method === 'refund')) return null;
        $matches = $rows->filter(fn ($row) => Payment::isReceiptOf($row, $report->id, $report->payment_id));
        $payment = $matches->first();
        if ($matches->count() !== 1 || !$payment || Payment::isCreditMovement($payment)
            || ($payment->payment_report_id !== null && (int) $payment->payment_report_id !== (int) $report->id)
            || ($report->payment_id !== null && (int) $report->payment_id !== (int) $payment->id)
            || (float) $payment->Amount !== (float) $report->reported_amount
            || !in_array($payment->Method, ['cash', 'transfer', 'card', 'line_pay'], true)
            || $payment->Method !== $report->payment_method
            || substr((string) $payment->PaidAt, 0, 10) !== $report->payment_date?->toDateString()) return null;

        if (PaymentReport::where('payment_id', $payment->id)->whereKeyNot($report->id)
            ->where('status', 'confirmed')->whereNull('voided_at')->exists()) return null;
        // Internal transfers move credit without reversing the family's payment.
        $cash = $rows->reject(fn ($row) => Payment::isCreditMovement($row) || $row->Method === 'transfer_out')
            ->sum(fn ($row) => Payment::isReversal($row) ? -abs((float) $row->Amount) : (float) $row->Amount);
        if ($cash < (float) $payment->Amount) return null;

        return $payment;
    }
}
